<?php
declare(strict_types=1);
require_once __DIR__ . '/relationship-remediation.php';

/*
 * Owner screen for relationship remediation. It only collects input and shows
 * what the engine returns; every rule is enforced by relationship-remediation.php.
 * The dashboard has no scripts (CSP), so each step is a server-side form.
 * A batch is a prepared manifest run in chunks: each chunk is previewed and
 * confirmed by the owner. No button selects or repairs records by itself.
 */

const REMEDIATION_MANIFEST_MAX = 2000;
const REMEDIATION_MANIFEST_BYTES = 4_000_000;
/** Human decisions: a manifest cannot carry them, the owner states them on the screen. */
const REMEDIATION_OWNER_DECISIONS = ['scientificApproval', 'evidenceVerification', 'mergeApproved', 'acknowledgeContentRemoval', 'allowArchived'];

function remediationLang(): string
{
    if (is_string($_GET['lang'] ?? null) && in_array($_GET['lang'], ['ar', 'en'], true)) $_SESSION['remediation_lang'] = $_GET['lang'];
    return ($_SESSION['remediation_lang'] ?? 'ar') === 'en' ? 'en' : 'ar';
}

function remediationText(string $ar, string $en): string
{
    return remediationLang() === 'en' ? $en : $ar;
}

/** @return array{actor: string, principal: string, authority: string, ownerConfirmed: bool, origin: string} */
function remediationAdminContext(array $user): array
{
    // The role comes from the signed-in account, never from the form.
    if (($user['role'] ?? '') !== 'owner') throw new InvalidArgumentException('إصلاح العلاقات متاح للمالك فقط. / Owner only.');
    return ['actor' => (string) ($user['username'] ?? ('user:' . $user['id'])), 'principal' => 'user:' . (int) $user['id'],
        'authority' => 'owner', 'ownerConfirmed' => field('owner_confirm') === '1', 'origin' => 'dashboard'];
}

function remediationLines(string $name): array
{
    $out = [];
    foreach (preg_split('/\R/u', field($name)) ?: [] as $line) {
        if (trim($line) !== '') $out[] = trim($line);
    }
    return $out;
}

function remediationEvidenceText(array $evidence): string
{
    return implode("\n", array_map(static fn (array $e): string => implode(' | ', [$e['sourceId'] ?? '', $e['reference'] ?? '',
        $e['note']['ar'] ?? '', $e['note']['en'] ?? '']), $evidence));
}

function remediationParseEvidence(string $name): array
{
    return array_map(static function (string $line): array {
        [$source, $reference, $ar, $en] = array_pad(array_map('trim', explode('|', $line, 4)), 4, '');
        return ['sourceId' => $source === '' ? null : $source, 'reference' => $reference, 'note' => ['ar' => $ar, 'en' => $en]];
    }, remediationLines($name));
}

/** Build the engine request from the form. Only what differs from the current record is sent as a change. */
function remediationAdminRequest(PDO $db): array
{
    $type = field('operation_type');
    $id = field('id');
    $old = remediationFind($db, $id);
    if ($old === null) throw new InvalidArgumentException('العلاقة غير موجودة. / Relationship not found.');
    $request = ['type' => $type, 'relationshipId' => $id, 'expectedRevision' => (int) field('revision'), 'reason' => field('reason')];
    $changed = static fn (string $name, string $current): bool => str_replace("\r\n", "\n", trim(field($name))) !== trim($current);

    $content = [];
    if ($changed('evidence', remediationEvidenceText($old['evidence']))) $content['evidence'] = remediationParseEvidence('evidence');
    if ($changed('references', implode("\n", $old['references']))) $content['references'] = remediationLines('references');
    if ($changed('topics', implode("\n", $old['topics']))) $content['topics'] = remediationLines('topics');
    if ($changed('description_ar', $old['description']['ar']) || $changed('description_en', $old['description']['en'])) {
        $content['description'] = ['ar' => field('description_ar'), 'en' => field('description_en')];
    }
    $excluded = array_map(static function (string $line): array {
        [$source, $reference, $reason] = array_pad(array_map('trim', explode('|', $line, 3)), 3, '');
        return ['sourceId' => $source, 'reference' => $reference, 'reason' => $reason];
    }, remediationLines('excluded'));
    if ($excluded !== []) $request['excludedEvidence'] = $excluded;
    if (field('approval_confirmed') === '1') $request['scientificApproval'] = ['confirmed' => true, 'note' => field('approval_note')];
    if (field('allow_archived') === '1') $request['allowArchived'] = true;

    switch ($type) {
        case 'REPLACE_RELATIONSHIP':
        case 'LEGACY_REMEDIATION_PROPOSAL':
            $replacement = $type === 'REPLACE_RELATIONSHIP' ? $content : [];
            foreach (['sourceType', 'sourceId', 'targetType', 'targetId', 'relationType', 'direction'] as $name) {
                $value = trim(field($name));
                if ($value !== '' && $value !== $old[$name]) $replacement[$name] = $value;
            }
            $request['replacement'] = $replacement;
            if ($type === 'REPLACE_RELATIONSHIP') $request['publicationPlan'] = field('publication_plan') === 'switch' ? 'switch' : 'stage';
            break;
        case 'LINK_EXISTING_REPLACEMENT':
        case 'FINALIZE_REPLACEMENT':
            $newId = trim(field('replacement_id'));
            if ($type === 'FINALIZE_REPLACEMENT') $newId = (string) (remediationCurrentLink($db, $id)['new_id'] ?? '');
            else {
                $request['replacementId'] = $newId;
                $request['publicationPlan'] = field('publication_plan') === 'switch' ? 'switch' : 'stage';
            }
            // The revision shown in the preview; a later edit makes the commit fail.
            $new = $newId === '' ? null : remediationFind($db, $newId);
            if ($new !== null) $request['replacementExpectedRevision'] = $new['revision'];
            break;
        case 'MERGE_RELATIONSHIPS':
            $request['merge'] = array_map(static fn (string $loser): array => ['id' => $loser, 'expectedRevision' => remediationFind($db, $loser)['revision'] ?? 0],
                remediationLines('merge_ids'));
            $request['mergeApproved'] = field('merge_approved') === '1';
            break;
        case 'REFRESH_CONTENT_REVISION':
            foreach (['source', 'target'] as $end) {
                if (field($end . 'Revision') !== '') $request[$end . 'Revision'] = (int) field($end . 'Revision');
            }
            if (field('evidence_verified') === '1') $request['evidenceVerification'] = ['confirmed' => true, 'note' => field('verification_note')];
            break;
        case 'UPDATE_EVIDENCE':
            $request['changes'] = $content;
            break;
        case 'RETIRE_RELATIONSHIP':
            $request['acknowledgeContentRemoval'] = field('acknowledge_removal') === '1';
            break;
    }
    return $request;
}

function relationshipRemediationAdminAction(PDO $db, array $user, string $action): string
{
    remediationTables($db);
    $context = remediationAdminContext($user);
    $state = is_array($_SESSION['remediation'] ?? null) ? $_SESSION['remediation'] : [];
    if (str_starts_with($action, 'relationship_remediation_batch_')) return remediationBatchAction($db, $context, $action);
    switch ($action) {
        case 'relationship_remediation_close':
            unset($_SESSION['remediation']);
            return remediationText('أُغلقت شاشة الإصلاح.', 'Remediation screen closed.');
        case 'relationship_remediation_preview':
            $request = remediationAdminRequest($db);
            $plan = relationshipRemediationPreview($db, $request, $context);
            $_SESSION['remediation'] = ['id' => $request['relationshipId'], 'request' => $request, 'preview' => $plan, 'key' => 'ui-' . bin2hex(random_bytes(12))];
            return remediationText('هذه معاينة فقط؛ لم يتغير شيء.', 'Preview only; nothing changed.');
        case 'relationship_remediation_commit':
            $request = json_decode(field('request'), true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($request)) throw new InvalidArgumentException('Invalid request');
            // The token is bound to this exact request, so an edited hidden field is refused.
            $done = relationshipRemediationCommit($db, $request, field('confirmation'), field('idempotency_key'), $context);
            $_SESSION['remediation'] = ['id' => (string) ($request['relationshipId'] ?? '')];
            return remediationText('نُفذت العملية ', 'Operation executed: ') . $done['operationId'] . ' (' . $done['status'] . ').';
        case 'relationship_remediation_rollback_preview':
            $plan = relationshipRemediationRollbackPreview($db, field('operation_id'), $context);
            $_SESSION['remediation'] = ['id' => (string) ($state['id'] ?? field('id')), 'rollback' => $plan, 'key' => 'ui-' . bin2hex(random_bytes(12))];
            return remediationText('معاينة تراجع؛ لم يتغير شيء.', 'Rollback preview; nothing changed.');
        case 'relationship_remediation_rollback':
            $done = relationshipRemediationRollback($db, field('operation_id'), field('reason'), field('confirmation'), field('idempotency_key'), $context);
            $_SESSION['remediation'] = ['id' => (string) ($state['id'] ?? '')];
            return remediationText('تم التراجع عن العملية ', 'Rolled back: ') . $done['operationId'] . '.';
    }
    throw new InvalidArgumentException('إجراء غير معروف. / Unknown action.');
}

/** The operations of a prepared manifest, with every owner decision removed. */
function remediationManifest(string $json): array
{
    if (strlen($json) > REMEDIATION_MANIFEST_BYTES) throw new InvalidArgumentException('الملف كبير جدًا. / The manifest is too large.');
    $data = json_decode($json, true, 32);
    $operations = is_array($data) && array_key_exists('operations', $data) ? $data['operations'] : $data;
    if (!is_array($operations) || !array_is_list($operations) || $operations === [] || count($operations) > REMEDIATION_MANIFEST_MAX
        || array_filter($operations, static fn (mixed $o): bool => !is_array($o)) !== []) {
        throw new InvalidArgumentException('JSON: {"operations": [...]} — 1-' . REMEDIATION_MANIFEST_MAX . ' عملية / operations.');
    }
    return array_map(static fn (array $o): array => array_diff_key($o, array_flip(REMEDIATION_OWNER_DECISIONS)), $operations);
}

/** The next chunk as an engine request, with the decisions the owner ticked applying to all of it. */
function remediationBatchRequest(array $batch): array
{
    $decisions = [];
    foreach (['approval' => 'scientificApproval', 'verification' => 'evidenceVerification'] as $name => $key) {
        if (field($name . '_confirmed') === '1') $decisions[$key] = ['confirmed' => true, 'note' => field($name . '_note')];
    }
    if (field('merge_approved') === '1') $decisions['mergeApproved'] = true;
    if (field('acknowledge_removal') === '1') $decisions['acknowledgeContentRemoval'] = true;
    if (field('allow_archived') === '1') $decisions['allowArchived'] = true;
    $chunk = array_slice($batch['operations'], $batch['offset'], REMEDIATION_MAX_BATCH);
    return ['operations' => array_map(static fn (array $o): array => $o + $decisions, $chunk),
        'atomicity' => field('atomicity') === 'per_operation' ? 'per_operation' : 'batch'];
}

function remediationBatchAction(PDO $db, array $context, string $action): string
{
    $batch = is_array($_SESSION['remediation_batch'] ?? null) ? $_SESSION['remediation_batch'] : null;
    if ($action === 'relationship_remediation_batch_load') {
        $upload = $_FILES['manifest_file']['tmp_name'] ?? '';
        $json = is_string($upload) && $upload !== '' && is_uploaded_file($upload)
            ? (string) file_get_contents($upload, false, null, 0, REMEDIATION_MANIFEST_BYTES + 1) : field('manifest');
        $_SESSION['remediation_batch'] = ['operations' => remediationManifest($json), 'offset' => 0, 'done' => 0, 'failed' => []];
        return remediationText('حُمّلت الدفعة؛ لم يتغير شيء.', 'Manifest loaded; nothing changed.');
    }
    if ($action === 'relationship_remediation_batch_close') {
        unset($_SESSION['remediation_batch']);
        return remediationText('أُغلقت الدفعة.', 'Batch closed.');
    }
    if ($batch === null || $batch['offset'] >= count($batch['operations'])) throw new InvalidArgumentException('لا توجد دفعة مفتوحة. / No open batch.');
    switch ($action) {
        case 'relationship_remediation_batch_preview':
            $request = remediationBatchRequest($batch);
            $_SESSION['remediation_batch']['request'] = $request;
            $_SESSION['remediation_batch']['preview'] = relationshipRemediationPreview($db, $request, $context);
            $_SESSION['remediation_batch']['key'] = 'ui-' . bin2hex(random_bytes(12));
            return remediationText('هذه معاينة فقط؛ لم يتغير شيء.', 'Preview only; nothing changed.');
        case 'relationship_remediation_batch_commit':
            if (!isset($batch['preview']['confirmation'])) throw new InvalidArgumentException('عاين الدفعة أولًا. / Preview first.');
            $ready = count(array_filter($batch['preview']['operations'], static fn (array $o): bool => $o['committable']));
            if (field('confirm_count') !== (string) $ready) {
                throw new InvalidArgumentException('اكتب عدد العمليات التي ستنفذ كما يظهر: ' . $ready . ' / Type the number of operations to run.');
            }
            $done = relationshipRemediationCommit($db, $batch['request'], $batch['preview']['confirmation'], $batch['key'], $context);
            $failed = [];
            foreach ($done['results'] as $index => $result) {
                if (($result['status'] ?? '') === 'failed') {
                    $failed[] = ['relationshipId' => (string) ($batch['request']['operations'][$index]['relationshipId'] ?? ''), 'code' => (string) ($result['code'] ?? '')];
                }
            }
            $ran = count($done['results']) - count($failed);
            $_SESSION['remediation_batch'] = ['operations' => $batch['operations'], 'offset' => $batch['offset'] + count($batch['request']['operations']),
                'done' => $batch['done'] + $ran, 'failed' => array_merge($batch['failed'], $failed)];
            return remediationText('نُفذت ' . $ran . ' عملية ولم تنفذ ' . count($failed) . '.', 'Executed ' . $ran . ', not executed ' . count($failed) . '.');
        case 'relationship_remediation_batch_skip':
            $skipped = array_slice($batch['operations'], $batch['offset'], REMEDIATION_MAX_BATCH);
            $_SESSION['remediation_batch'] = ['operations' => $batch['operations'], 'offset' => $batch['offset'] + count($skipped), 'done' => $batch['done'],
                'failed' => array_merge($batch['failed'], array_map(static fn (array $o): array => ['relationshipId' => (string) ($o['relationshipId'] ?? ''), 'code' => 'SKIPPED'], $skipped))];
            return remediationText('تُركت المجموعة دون تنفيذ.', 'Chunk skipped; nothing ran.');
    }
    throw new InvalidArgumentException('إجراء غير معروف. / Unknown action.');
}

function remediationBatchPanel(): void
{
    $batch = is_array($_SESSION['remediation_batch'] ?? null) ? $_SESSION['remediation_batch'] : null;
    ?>
    <section class="panel">
      <h2><?= e(remediationText('دفعة إصلاحات', 'Repair batch')) ?></h2>
      <?php if ($batch === null): ?>
        <p><?= e(remediationText('الصق ملف العمليات الجاهز. كل 100 عملية تُعاين وتُؤكد مرة واحدة، والقرارات العلمية تحددها أنت هنا لا الملف.',
            'Paste a prepared manifest. Each 100 operations are previewed and confirmed once; scientific decisions are yours here, not the file\'s.')) ?></p>
        <form method="post" enctype="multipart/form-data">
          <?php controls('relationship_remediation_batch_load'); ?>
          <textarea name="manifest" rows="6" dir="ltr" placeholder='{"operations": [...]}'></textarea>
          <input type="file" name="manifest_file" accept=".json,application/json">
          <button class="primary"><?= e(remediationText('تحميل', 'Load')) ?></button>
        </form>
      <?php else: $total = count($batch['operations']); ?>
        <p><?= e(remediationText('الإجمالي', 'Total')) ?> <?= e((string) $total) ?> · <?= e(remediationText('نُفذ', 'executed')) ?> <?= e((string) $batch['done']) ?>
          · <?= e(remediationText('لم يُنفذ', 'not executed')) ?> <?= e((string) count($batch['failed'])) ?> · <?= e(remediationText('المتبقي', 'remaining')) ?> <?= e((string) max(0, $total - $batch['offset'])) ?></p>
        <?php foreach (array_slice($batch['failed'], -100) as $failure): ?><p><small><bdi><?= e($failure['relationshipId'] . ' — ' . $failure['code']) ?></bdi></small></p><?php endforeach; ?>
        <?php if ($batch['offset'] < $total): ?>
          <form method="post">
            <?php controls('relationship_remediation_batch_preview'); ?>
            <label><input type="checkbox" name="approval_confirmed" value="1"> <?= e(remediationText('راجعت كل النسخ الجديدة في هذه المجموعة وأعتمدها علميًا', 'I reviewed every new version in this chunk and scientifically approve them')) ?></label>
            <input name="approval_note" dir="auto" placeholder="<?= e(remediationText('ملاحظة الاعتماد', 'Approval note')) ?>">
            <label><input type="checkbox" name="verification_confirmed" value="1"> <?= e(remediationText('تحققت من الأدلة بعد تغير المحتوى', 'I verified the evidence after the content change')) ?></label>
            <input name="verification_note" dir="auto" placeholder="<?= e(remediationText('ملاحظة التحقق', 'Verification note')) ?>">
            <label><input type="checkbox" name="merge_approved" value="1"> <?= e(remediationText('أوافق على عمليات الدمج', 'I approve the merges')) ?></label>
            <label><input type="checkbox" name="acknowledge_removal" value="1"> <?= e(remediationText('أقر أن السحب يزيل علاقات عن المستخدمين', 'I acknowledge retiring removes links for users')) ?></label>
            <label><input type="checkbox" name="allow_archived" value="1"> <?= e(remediationText('السماح بتعديل المؤرشف', 'Allow changing archived records')) ?></label>
            <label><?= e(remediationText('طريقة التنفيذ', 'Execution')) ?> <select name="atomicity">
              <option value="batch"><?= e(remediationText('الكل أو لا شيء (لكل مجموعة)', 'All or nothing (per chunk)')) ?></option>
              <option value="per_operation"><?= e(remediationText('كل عملية وحدها، وتخطي الممنوع', 'Each on its own, skipping blocked')) ?></option></select></label>
            <button class="primary"><?= e(remediationText('معاينة المجموعة التالية', 'Preview next chunk')) ?></button>
          </form>
          <form method="post"><?php controls('relationship_remediation_batch_skip'); ?><button class="quiet"><?= e(remediationText('تخطي هذه المجموعة', 'Skip this chunk')) ?></button></form>
        <?php endif; ?>
        <?php if (isset($batch['preview'])): remediationBatchPreviewPanel($batch['preview']); endif; ?>
        <form method="post"><?php controls('relationship_remediation_batch_close'); ?><button class="quiet"><?= e(remediationText('إغلاق الدفعة', 'Close batch')) ?></button></form>
      <?php endif; ?>
    </section>
    <?php
}

function remediationBatchPreviewPanel(array $preview): void
{
    $operations = $preview['operations'];
    $ready = count(array_filter($operations, static fn (array $o): bool => $o['committable']));
    $published = count(array_filter($operations, static fn (array $o): bool => $o['committable'] && ($o['oldPublicationStatus'] ?? '') === 'published'));
    $classes = array_count_values(array_column($operations, 'classification'));
    ?>
    <h3><?= e(remediationText('المعاينة', 'Preview')) ?>: <?= e((string) $ready) ?> / <?= e((string) count($operations)) ?> <?= e(remediationText('جاهزة', 'ready')) ?></h3>
    <p><?php foreach ($classes as $class => $count): ?><span class="badge"><?= e($class . ' ' . $count) ?></span> <?php endforeach; ?></p>
    <?php if ($published > 0): ?><p><span class="badge warn"><?= e(remediationText('تحذير: ' . $published . ' علاقة منشورة ستتأثر.', 'Warning: ' . $published . ' published relationships are affected.')) ?></span></p><?php endif; ?>
    <table>
      <tr><th>id</th><th><?= e(remediationText('الحالي', 'Current')) ?></th><th><?= e(remediationText('المقترح', 'Proposed')) ?></th><th><?= e(remediationText('النتيجة', 'Result')) ?></th></tr>
      <?php foreach ($operations as $operation): $old = $operation['oldRecord']; ?>
        <tr><td><bdi><?= e((string) ($operation['oldRelationshipId'] ?? '—')) ?></bdi><br><small><?= e((string) ($operation['oldPublicationStatus'] ?? '')) ?></small></td>
          <td dir="ltr"><?= $old === null ? '—' : e($old['sourceType'] . ':' . $old['sourceId'] . ' → ' . $old['targetType'] . ':' . $old['targetId'] . ' (' . $old['relationType'] . ')') ?></td>
          <td dir="ltr"><?= $operation['proposedSource'] === null ? '—' : e($operation['proposedSource']['type'] . ':' . $operation['proposedSource']['id'] . ' → ' . $operation['proposedTarget']['type'] . ':' . $operation['proposedTarget']['id'] . ' (' . $operation['proposedRelationType'] . ')') ?></td>
          <td><?= e($operation['classification']) ?><?php if ($operation['blockers'] !== []): ?><br><small dir="ltr"><?= e($operation['blockers'][0]['code'] . ': ' . $operation['blockers'][0]['message']) ?></small><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </table>
    <?php if ($preview['confirmation'] !== null): ?>
      <form method="post">
        <?php controls('relationship_remediation_batch_commit'); ?>
        <label><input type="checkbox" name="owner_confirm" value="1" required> <?= e(remediationText('راجعت الجدول وأؤكد التنفيذ', 'I reviewed the table and confirm')) ?></label>
        <label><?= e(remediationText('اكتب عدد العمليات التي ستنفذ', 'Type the number of operations to run')) ?> (<?= e((string) $ready) ?>) <input name="confirm_count" inputmode="numeric" required></label>
        <button class="primary danger"><?= e(remediationText('تنفيذ المجموعة', 'Execute chunk')) ?></button>
      </form>
    <?php else: ?>
      <p><?= e(remediationText('لا يمكن التنفيذ: عالج الموانع أو اختر تنفيذ كل عملية وحدها.', 'Cannot execute: resolve the blockers or choose per-operation execution.')) ?></p>
    <?php endif; ?>
    <?php
}

/** One record as label => value, for the side-by-side comparison. */
function remediationColumn(?array $record): array
{
    if ($record === null) return [];
    return ['id' => $record['id'] ?? '—', 'revision' => (string) ($record['revision'] ?? '—'), 'status' => (string) ($record['publicationStatus'] ?? '—'),
        'source' => $record['sourceType'] . ':' . $record['sourceId'] . ($record['sourceRevision'] === null ? '' : ' @' . $record['sourceRevision']),
        'target' => $record['targetType'] . ':' . $record['targetId'] . ($record['targetRevision'] === null ? '' : ' @' . $record['targetRevision']),
        'relationType' => $record['relationType'], 'direction' => $record['direction'],
        'description.ar' => $record['description']['ar'], 'description.en' => $record['description']['en'],
        'evidence' => remediationEvidenceText($record['evidence']), 'references' => implode("\n", $record['references']),
        'topics' => implode("\n", $record['topics'])];
}

function remediationList(array $items, string $class = 'badge warn'): void
{
    foreach ($items as $item): ?><p><span class="<?= e($class) ?>" dir="auto"><?= e($item) ?></span></p><?php endforeach;
}

function remediationPreviewPanel(PDO $db, array $state): void
{
    $plan = $state['preview'];
    $old = $plan['oldRecord'];
    $request = $state['request'];
    $proposed = null;
    if ($plan['proposedSource'] !== null) {
        $proposed = ['id' => $plan['replacementRelationshipId'] ?? $old['id'], 'revision' => null,
            'publicationStatus' => $plan['expectedNewStatus']['replacement'] ?? $plan['expectedNewStatus']['old'] ?? $old['publicationStatus'],
            'sourceType' => $plan['proposedSource']['type'], 'sourceId' => $plan['proposedSource']['id'], 'sourceRevision' => $plan['proposedSource']['revision'],
            'targetType' => $plan['proposedTarget']['type'], 'targetId' => $plan['proposedTarget']['id'], 'targetRevision' => $plan['proposedTarget']['revision'],
            'relationType' => $plan['proposedRelationType'], 'direction' => $plan['proposedDirection'], 'description' => $plan['proposedDescription'],
            'evidence' => $plan['proposedEvidence'], 'references' => $plan['proposedReferences'], 'topics' => $plan['proposedTopics']];
    }
    $left = remediationColumn($old);
    $right = remediationColumn($proposed);
    ?>
    <section class="panel">
      <h2><?= e(remediationText('المعاينة', 'Preview')) ?> — <span class="badge <?= $plan['committable'] ? 'published' : 'warn' ?>"><?= e($plan['classification']) ?></span></h2>
      <p><bdi><?= e($plan['operationId']) ?></bdi></p>
      <table>
        <tr><th></th><th><?= e(remediationText('الحالي', 'Current')) ?></th><th><?= e(remediationText('المقترح', 'Proposed')) ?></th></tr>
        <?php foreach ($left as $label => $value): $next = $right[$label] ?? '—'; ?>
          <tr><th><bdi><?= e($label) ?></bdi></th><td dir="auto"><?= nl2br(e($value)) ?></td>
            <td dir="auto"><?php if ($right !== [] && $next !== $value): ?><strong><?= nl2br(e($next)) ?></strong><?php else: ?><?= nl2br(e($next)) ?><?php endif; ?></td></tr>
        <?php endforeach; ?>
      </table>
      <p><strong><?= e(remediationText('أثر النشر', 'Publication impact')) ?>:</strong> <span dir="ltr"><?= e($plan['publicationImpact']) ?></span></p>
      <p><strong><?= e(remediationText('أثر المراجعة', 'Review impact')) ?>:</strong> <span dir="ltr"><?= e($plan['reviewImpact']) ?></span></p>
      <p><strong><?= e(remediationText('المحتوى المتأثر', 'Affected content')) ?>:</strong> <bdi><?= e(implode('، ', $plan['affectedContent'])) ?></bdi></p>
      <p><strong><?= e(remediationText('التراجع', 'Rollback')) ?>:</strong> <span dir="ltr"><?= e($plan['rollbackAvailability']) ?></span></p>
      <?php remediationList(array_map(static fn (array $b): string => $b['code'] . ': ' . $b['message'], $plan['blockers'])); ?>
      <?php remediationList($plan['warnings']); ?>
      <?php remediationList(array_map(static fn (array $d): string => 'excluded: ' . $d['evidence']['reference'] . ' — ' . ($d['reason'] ?? '?'), $plan['preservationPlan']['excludedEvidence'])); ?>
      <?php if ($plan['existingEquivalentRelationshipId'] !== null): ?><p><?= e(remediationText('علاقة مكافئة موجودة', 'Existing equivalent')) ?>: <bdi><?= e($plan['existingEquivalentRelationshipId']) ?></bdi></p><?php endif; ?>
      <?php if ($plan['committable']): ?>
        <?php if (($plan['oldPublicationStatus'] ?? '') === 'published'): ?>
          <p><span class="badge warn"><?= e(remediationText('تحذير: هذه العلاقة منشورة. التنفيذ قد يغيّر ما يراه المستخدمون.', 'Warning: this relationship is published. Executing may change what users see.')) ?></span></p>
        <?php endif; ?>
        <form method="post">
          <?php controls('relationship_remediation_commit'); ?>
          <input type="hidden" name="request" value="<?= e(catalogJson($request)) ?>">
          <input type="hidden" name="confirmation" value="<?= e((string) $plan['confirmation']) ?>">
          <input type="hidden" name="idempotency_key" value="<?= e($state['key']) ?>">
          <label><input type="checkbox" name="owner_confirm" value="1" required> <?= e(remediationText('راجعت المقارنة وأؤكد تنفيذها كما هي', 'I reviewed the comparison and confirm executing exactly this')) ?></label>
          <button class="primary danger"><?= e(remediationText('تنفيذ', 'Execute')) ?></button>
        </form>
      <?php else: ?>
        <p><?= e(remediationText('لا يمكن التنفيذ. عالج الموانع ثم أعد المعاينة.', 'Cannot execute. Resolve the blockers and preview again.')) ?></p>
      <?php endif; ?>
    </section>
    <?php
}

function remediationForm(PDO $db, array $record): void
{
    $link = remediationCurrentLink($db, $record['id']);
    $types = $record['readOnly'] ? ['LEGACY_REMEDIATION_PROPOSAL'] : array_values(array_diff(REMEDIATION_TYPES, ['LEGACY_REMEDIATION_PROPOSAL']));
    if (($link['state'] ?? '') !== 'staged') $types = array_values(array_diff($types, ['FINALIZE_REPLACEMENT']));
    $labels = ['REFRESH_CONTENT_REVISION' => ['تحديث إصدار المحتوى', 'Refresh content revision'], 'UPDATE_EVIDENCE' => ['تعديل الأدلة', 'Update evidence'],
        'REPLACE_RELATIONSHIP' => ['استبدال بعلاقة صحيحة', 'Replace'], 'LINK_EXISTING_REPLACEMENT' => ['اختيار بديل موجود', 'Use existing replacement'],
        'FINALIZE_REPLACEMENT' => ['اعتماد البديل المجهّز', 'Finalize staged replacement'], 'MERGE_RELATIONSHIPS' => ['دمج علاقات في هذه', 'Merge into this one'],
        'RETIRE_RELATIONSHIP' => ['سحب العلاقة', 'Retire'], 'LEGACY_REMEDIATION_PROPOSAL' => ['اقتراح لسجل قديم (بلا تغيير)', 'Legacy proposal (no change)']];
    ?>
    <form method="post">
      <?php controls('relationship_remediation_preview'); ?>
      <input type="hidden" name="id" value="<?= e($record['id']) ?>"><input type="hidden" name="revision" value="<?= e((string) $record['revision']) ?>">
      <div class="row">
        <select name="operation_type" aria-label="operation"><?php foreach ($types as $type): ?><option value="<?= e($type) ?>"><?= e(remediationText(...$labels[$type])) ?></option><?php endforeach; ?></select>
        <input name="reason" required maxlength="1000" dir="auto" placeholder="<?= e(remediationText('سبب العملية (إلزامي)', 'Reason (required)')) ?>">
      </div>
      <fieldset><legend><?= e(remediationText('للاستبدال: الطرفان ونوع العلاقة', 'Replacement: ends and relation type')) ?></legend>
        <div class="row">
          <?php foreach (['sourceType', 'sourceId', 'targetType', 'targetId'] as $name): ?>
            <label><bdi><?= e($name) ?></bdi> <input name="<?= e($name) ?>" value="<?= e($record[$name]) ?>" dir="ltr"></label>
          <?php endforeach; ?>
          <label><bdi>relationType</bdi> <select name="relationType"><?php foreach (relationshipTypes() as $code => $definition): ?><option value="<?= e($code) ?>" <?= $code === $record['relationType'] ? 'selected' : '' ?>><?= e($code) ?></option><?php endforeach; ?></select></label>
          <label><bdi>direction</bdi> <select name="direction"><?php foreach (RELATIONSHIP_DIRECTIONS as $direction): ?><option value="<?= e($direction) ?>" <?= $direction === $record['direction'] ? 'selected' : '' ?>><?= e($direction) ?></option><?php endforeach; ?></select></label>
        </div>
        <label><?= e(remediationText('خطة النشر', 'Publication plan')) ?>
          <select name="publication_plan"><option value="stage"><?= e(remediationText('تجهيز مسودة وإبقاء القديمة', 'Stage a draft, keep the old one live')) ?></option><option value="switch"><?= e(remediationText('تبديل ونشر في خطوة واحدة', 'Publish and switch in one step')) ?></option></select></label>
      </fieldset>
      <fieldset><legend><?= e(remediationText('الوصف والأدلة', 'Description and evidence')) ?></legend>
        <label>description.ar <textarea name="description_ar" dir="rtl"><?= e($record['description']['ar']) ?></textarea></label>
        <label>description.en <textarea name="description_en" dir="ltr"><?= e($record['description']['en']) ?></textarea></label>
        <label><?= e(remediationText('الأدلة: سطر لكل دليل — sourceId | reference | note ar | note en', 'Evidence, one per line: sourceId | reference | note ar | note en')) ?>
          <textarea name="evidence" rows="4" dir="auto"><?= e(remediationEvidenceText($record['evidence'])) ?></textarea></label>
        <label>references <textarea name="references" dir="auto"><?= e(implode("\n", $record['references'])) ?></textarea></label>
        <label>topics <textarea name="topics" dir="auto"><?= e(implode("\n", $record['topics'])) ?></textarea></label>
        <label><?= e(remediationText('أدلة مستبعدة: sourceId | reference | السبب', 'Excluded evidence: sourceId | reference | reason')) ?><textarea name="excluded" dir="auto"></textarea></label>
      </fieldset>
      <fieldset><legend><?= e(remediationText('للبديل الموجود أو الدمج', 'Existing replacement or merge')) ?></legend>
        <label><?= e(remediationText('معرّف البديل الموجود', 'Existing replacement id')) ?> <input name="replacement_id" dir="ltr"></label>
        <label><?= e(remediationText('معرّفات تُدمج هنا (سطر لكل معرّف)', 'Ids to merge into this one (one per line)')) ?><textarea name="merge_ids" dir="ltr"></textarea></label>
        <label><input type="checkbox" name="merge_approved" value="1"> <?= e(remediationText('راجعت العلاقات وأوافق على دمجها', 'I reviewed them and approve the merge')) ?></label>
      </fieldset>
      <fieldset><legend><?= e(remediationText('المراجعة والتأكيدات', 'Review and confirmations')) ?></legend>
        <div class="row">
          <label>sourceRevision <input name="sourceRevision" inputmode="numeric" value="<?= e((string) (remediationEndpoint($db, $record['sourceType'], $record['sourceId'])['revision'] ?? '')) ?>"></label>
          <label>targetRevision <input name="targetRevision" inputmode="numeric" value="<?= e((string) (remediationEndpoint($db, $record['targetType'], $record['targetId'])['revision'] ?? '')) ?>"></label>
        </div>
        <label><input type="checkbox" name="evidence_verified" value="1"> <?= e(remediationText('تحققت من أن الدليل ما زال صحيحًا بعد تغير المحتوى', 'I verified the evidence still holds after the content change')) ?></label>
        <input name="verification_note" dir="auto" placeholder="<?= e(remediationText('ملاحظة التحقق', 'Verification note')) ?>">
        <label><input type="checkbox" name="approval_confirmed" value="1"> <?= e(remediationText('أعتمد النسخة الجديدة علميًا (الاعتماد القديم لا ينتقل)', 'I scientifically approve the new version (the old approval does not carry over)')) ?></label>
        <input name="approval_note" dir="auto" placeholder="<?= e(remediationText('ملاحظة الاعتماد', 'Approval note')) ?>">
        <label><input type="checkbox" name="acknowledge_removal" value="1"> <?= e(remediationText('أقر أن السحب يزيل العلاقة عن المستخدمين', 'I acknowledge retiring removes it for users')) ?></label>
        <label><input type="checkbox" name="allow_archived" value="1"> <?= e(remediationText('السماح بتعديل علاقة مؤرشفة', 'Allow changing an archived relationship')) ?></label>
      </fieldset>
      <button class="primary"><?= e(remediationText('معاينة', 'Preview')) ?></button>
    </form>
    <?php
}

function remediationOperations(PDO $db, ?string $relationshipId): void
{
    $operations = relationshipRemediationList($db, 20, 0, $relationshipId);
    ?>
    <section class="panel">
      <h2><?= e(remediationText('سجل العمليات', 'Operations log')) ?> (<?= e((string) $operations['total']) ?>)</h2>
      <?php foreach ($operations['items'] as $operation): ?>
        <div class="row">
          <span><bdi><?= e($operation['operationId']) ?></bdi><br><small><bdi><?= e($operation['relationshipId']) ?></bdi></small></span>
          <span class="badge"><?= e($operation['operationType']) ?></span>
          <span class="badge <?= $operation['status'] === 'committed' ? 'published' : 'warn' ?>"><?= e($operation['status']) ?></span>
          <span><?= e($operation['executedBy'] . ' · ' . gmdate('Y-m-d H:i', $operation['executedAt'])) ?></span>
          <?php if ($operation['status'] === 'committed'): ?>
            <form method="post"><?php controls('relationship_remediation_rollback_preview'); ?>
              <input type="hidden" name="operation_id" value="<?= e($operation['operationId']) ?>"><input type="hidden" name="id" value="<?= e($operation['relationshipId']) ?>">
              <button class="quiet"><?= e(remediationText('معاينة التراجع', 'Preview rollback')) ?></button></form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if ($operations['items'] === []): ?><p><?= e(remediationText('لا توجد عمليات.', 'No operations.')) ?></p><?php endif; ?>
    </section>
    <?php
}

function relationshipRemediationAdminView(PDO $db, array $user): void
{
    if (($user['role'] ?? '') !== 'owner') return;
    remediationTables($db);
    $state = is_array($_SESSION['remediation'] ?? null) ? $_SESSION['remediation'] : [];
    $opened = is_string($_GET['remediate'] ?? null) ? $_GET['remediate'] : null;
    if ($opened !== null && $opened !== ($state['id'] ?? null)) $state = $_SESSION['remediation'] = ['id' => $opened];
    $id = (string) ($state['id'] ?? '');
    $record = $id === '' ? null : remediationFind($db, $id);
    $lang = remediationLang();
    ?>
    <div lang="<?= e($lang) ?>" dir="<?= $lang === 'en' ? 'ltr' : 'rtl' ?>">
    <?php if ($record !== null):
        $record = relationshipAnnotate($db, [$record])[0];
        $lineage = relationshipLineage($db, $id); ?>
      <section class="panel">
        <h2><?= e(remediationText('إصلاح العلاقة', 'Relationship remediation')) ?></h2>
        <p><a href="<?= e('/admin/?section=relationships&remediate=' . rawurlencode($id) . '&lang=' . ($lang === 'en' ? 'ar' : 'en')) ?>"><?= e($lang === 'en' ? 'العربية' : 'English') ?></a></p>
        <p><bdi><?= e($id) ?></bdi> · <span class="badge <?= $record['publicationStatus'] === 'published' ? 'published' : 'warn' ?>"><?= e($record['publicationStatus']) ?></span>
          · <?= e(remediationText('الإصدار', 'revision')) ?> <?= e((string) $record['revision']) ?> · <?= e($record['scientificReviewStatus']) ?></p>
        <?php if ($record['publicationStatus'] === 'published'): ?><p><span class="badge warn"><?= e(remediationText('علاقة منشورة: يراها المستخدمون.', 'Published: users can see it.')) ?></span></p><?php endif; ?>
        <?php if ($record['readOnly']): ?><p><span class="badge warn"><?= e(remediationText('سجل قديم محمي: لا يمكن تعديله من هنا، يُسجَّل اقتراح فقط.', 'Protected legacy record: it cannot be changed here; only a proposal can be recorded.')) ?></span></p><?php endif; ?>
        <table>
          <?php foreach (remediationColumn($record) as $label => $value): ?><tr><th><bdi><?= e($label) ?></bdi></th><td dir="auto"><?= nl2br(e($value)) ?></td></tr><?php endforeach; ?>
        </table>
        <?php foreach (relationshipReviews($db, $id) as $review): ?><p><small dir="auto"><?= e($review['decision'] . ' · r' . $review['revision'] . ' · ' . $review['reviewer'] . ' · ' . $review['note']) ?></small></p><?php endforeach; ?>
        <?php if ($lineage['links'] !== []): ?>
          <h3><?= e(remediationText('السلسلة', 'Lineage')) ?></h3>
          <?php foreach ($lineage['links'] as $link): ?>
            <p><bdi><?= e($link['oldRelationshipId']) ?></bdi> → <bdi><?= e($link['newRelationshipId'] ?? '—') ?></bdi>
              <span class="badge"><?= e($link['replacementType'] . ' · ' . $link['state']) ?></span> <span dir="auto"><?= e($link['replacementReason']) ?></span></p>
          <?php endforeach; ?>
        <?php endif; ?>
        <form method="post"><?php controls('relationship_remediation_close'); ?><button class="quiet"><?= e(remediationText('إغلاق', 'Close')) ?></button></form>
      </section>
      <?php if (isset($state['rollback'])): $plan = $state['rollback']; ?>
        <section class="panel">
          <h2><?= e(remediationText('معاينة التراجع', 'Rollback preview')) ?></h2>
          <p><bdi><?= e($plan['operationId']) ?></bdi> · <?= e($plan['operationType']) ?> · <span dir="ltr"><?= e($plan['publicationImpact']) ?></span></p>
          <?php foreach ($plan['restores'] as $restore): ?><p><bdi><?= e($restore['relationshipId']) ?></bdi> — <span dir="ltr"><?= e($restore['action'] . ' → ' . ($restore['publicationStatus'] ?? '')) ?></span></p><?php endforeach; ?>
          <?php remediationList(array_map(static fn (array $c): string => $c['relationshipId'] . ': ' . ($c['reason'] ?? ('changed to revision ' . ($c['currentRevision'] ?? '?'))), $plan['conflicts'])); ?>
          <?php if ($plan['committable']): ?>
            <form method="post">
              <?php controls('relationship_remediation_rollback'); ?>
              <input type="hidden" name="operation_id" value="<?= e($plan['operationId']) ?>"><input type="hidden" name="confirmation" value="<?= e((string) $plan['confirmation']) ?>">
              <input type="hidden" name="idempotency_key" value="<?= e($state['key']) ?>">
              <input name="reason" required maxlength="1000" dir="auto" placeholder="<?= e(remediationText('سبب التراجع', 'Rollback reason')) ?>">
              <label><input type="checkbox" name="owner_confirm" value="1" required> <?= e(remediationText('أؤكد التراجع', 'I confirm the rollback')) ?></label>
              <button class="primary danger"><?= e(remediationText('تراجع', 'Roll back')) ?></button>
            </form>
          <?php endif; ?>
        </section>
      <?php endif; ?>
      <?php if (isset($state['preview'])) remediationPreviewPanel($db, $state); ?>
      <section class="panel"><h2><?= e(remediationText('عملية جديدة', 'New operation')) ?></h2><?php remediationForm($db, $record); ?></section>
    <?php endif; ?>
    <?php remediationBatchPanel(); ?>
    <?php remediationOperations($db, null); ?>
    </div>
    <?php
}
