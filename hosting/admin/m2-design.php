<?php
declare(strict_types=1);

/*
 * M2 Design Studio additional draft controls (M2-R03-04):
 * revision restore and explicit reset of supported values.
 * These reuse the authoritative theme tables/revisions/validation in m2.php.
 */

function m2ThemeRestoreRevision(PDO $db, array $user, string $id, int $targetRevision, int $expectedRevision, string $reason = ''): array
{
    m2AssertAllowed($user, 'm2_theme_restore_revision', 'design_studio');
    if ($targetRevision < 1) throw new InvalidArgumentException(m2L('رقم المراجعة المطلوب غير صالح.', 'Requested revision number is invalid.'));
    return locked($db, function () use ($db, $user, $id, $targetRevision, $expectedRevision, $reason): array {
        m2AssertAllowed($user, 'm2_theme_restore_revision', 'design_studio');
        $row = m2ThemeRow($db, $id);
        if ($row === null) throw new InvalidArgumentException(m2L('الثيم غير موجود.', 'Theme not found.'));
        if (str_starts_with($id, 'compiled-') || in_array($row['status'], ['compiled','default','archived','deleted'], true) ||
            !empty($row['body']['provenance']['compiledDefault'])) {
            throw new InvalidArgumentException(m2L('الافتراضيات المجمّعة/المرتبطة محمية ولا يمكن استعادة مراجعة لها هنا.', 'Compiled/linked defaults are protected; a revision cannot be restored here.'));
        }
        if ($row['status'] !== 'draft') throw new InvalidArgumentException(m2L('استعادة المراجعة متاحة لمسودة الثيم النشطة فقط.', 'Revision restore is available for an active theme draft only.'));
        if ((int) $row['revision'] !== $expectedRevision) {
            throw new M2ConflictException(m2L('تعارض: تغيّر الثيم من محرر آخر.', 'Conflict: the theme changed in another editor.'), ['revision' => (int) $row['revision']]);
        }
        if ($targetRevision === $expectedRevision) throw new InvalidArgumentException(m2L('المراجعة المطلوبة هي المراجعة الحالية بالفعل.', 'Requested revision is already the current revision.'));
        $q = $db->prepare('SELECT body, actor, at FROM m2_theme_revisions WHERE theme_id=? AND revision=?');
        $q->execute([$id, $targetRevision]);
        $target = $q->fetch(PDO::FETCH_ASSOC);
        if ($target === false) throw new InvalidArgumentException(m2L('المراجعة المطلوبة غير موجودة.', 'Requested revision was not found.'));
        $old = json_decode((string) $target['body'], true);
        if (!is_array($old)) throw new InvalidArgumentException(m2L('مستند المراجعة المطلوبة تالف؛ لم تُستعد.', 'Requested revision document is damaged; nothing was restored.'));
        // Revalidate old content through the authoritative strict schema; untrusted metadata is not promoted.
        $old = m2ValidateDesignDocument($old);
        $current = m2ValidateDesignDocument($row['body']);
        $doc = $old;
        $doc['approvals'] = m2DesignDefaults()['approvals'];
        $doc['provenance'] = ['tokensSha256' => M2_DESIGN_TOKENS_SHA256];
        $doc['rights'] = ['status' => 'internal_draft', 'expiresAt' => null,
            'note' => 'Restored draft revision; repository brand assets only; no new redistribution right granted.'];
        // Keep the active draft's name if restoring would blank it is already validated; old name is restored intentionally.
        $doc = m2ValidateDesignDocument($doc);
        $newRevision = $expectedRevision + 1;
        $now = time();
        $body = encode($doc);
        if (strlen($body) > FEED_MAX_BYTES) throw new InvalidArgumentException(m2L('مستند الثيم يتجاوز الحد.', 'Theme document exceeds the size limit.'));
        $db->prepare("UPDATE m2_theme_documents SET name_ar=?, name_en=?, base_profile=?, status='draft', body=?, revision=?, updated_at=?, updated_by=? WHERE id=?")
            ->execute([$doc['name']['ar'], $doc['name']['en'], $doc['baseProfile'], $body, $newRevision, $now, m2Actor($user), $id]);
        $db->prepare('INSERT INTO m2_theme_revisions(theme_id, revision, body, actor, at, reason) VALUES(?,?,?,?,?,?)')
            ->execute([$id, $newRevision, $body, m2Actor($user), $now, mb_substr('restore revision v' . $targetRevision . ($reason !== '' ? '; ' . $reason : ''), 0, 200)]);
        m2Event($db, m2Actor($user), 'm2.theme.restore_revision', 'design_theme', $id,
            'from=' . $targetRevision . ';revision=' . $newRevision, 'success', $newRevision);
        return ['id' => $id, 'revision' => $newRevision, 'body' => $doc, 'restoredFrom' => $targetRevision];
    });
}

function m2ThemeReset(PDO $db, array $user, string $id, int $expectedRevision, string $scope, string $profile = '', bool $confirmed = false, string $reason = ''): array
{
    m2AssertAllowed($user, 'm2_theme_reset', 'design_studio');
    $scopes = ['all','palette','radius','textScale','tagline','icon','assets'];
    if (!in_array($scope, $scopes, true)) throw new InvalidArgumentException(m2L('نطاق إعادة الضبط غير معروف.', 'Unknown reset scope.'));
    if ($scope === 'palette' && !isset(PALETTE_PROFILES[$profile])) throw new InvalidArgumentException(m2L('بروفايل الألوان المطلوب غير معروف.', 'Requested palette profile is unknown.'));
    if ($scope === 'all' && !$confirmed) throw new InvalidArgumentException(m2L('أكد إعادة ضبط مسودة الثيم إلى القيم المدعومة.', 'Confirm resetting the theme draft to supported defaults.'));
    return locked($db, function () use ($db, $user, $id, $expectedRevision, $scope, $profile, $reason): array {
        m2AssertAllowed($user, 'm2_theme_reset', 'design_studio');
        $row = m2ThemeRow($db, $id);
        if ($row === null) throw new InvalidArgumentException(m2L('الثيم غير موجود.', 'Theme not found.'));
        if (str_starts_with($id, 'compiled-') || in_array($row['status'], ['compiled','default','archived','deleted'], true) ||
            !empty($row['body']['provenance']['compiledDefault'])) {
            throw new InvalidArgumentException(m2L('الافتراضيات المجمّعة/المرتبطة محمية ولا يمكن إعادة ضبطها.', 'Compiled/linked defaults are protected and cannot be reset.'));
        }
        if ($row['status'] !== 'draft') throw new InvalidArgumentException(m2L('إعادة الضبط متاحة لمسودة الثيم النشطة فقط.', 'Reset is available for an active theme draft only.'));
        if ((int) $row['revision'] !== $expectedRevision) {
            throw new M2ConflictException(m2L('تعارض: تغيّر الثيم من محرر آخر.', 'Conflict: the theme changed in another editor.'), ['revision' => (int) $row['revision']]);
        }
        $doc = m2ValidateDesignDocument($row['body']);
        $oldEncoded = encode($doc);
        $defaults = m2DesignDefaults();
        $tokens = m2DesignTokens();
        if ($scope === 'all') {
            $name = $doc['name'];
            $baseProfile = $doc['baseProfile'];
            $doc = $defaults;
            $doc['name'] = $name;
            $doc['baseProfile'] = $baseProfile;
            $doc['approvals'] = $defaults['approvals'];
            $doc['provenance'] = ['tokensSha256' => M2_DESIGN_TOKENS_SHA256];
            $doc['rights'] = ['status' => 'internal_draft', 'expiresAt' => null,
                'note' => 'Reset to supported defaults; repository brand assets only; no new redistribution right granted.'];
        } elseif ($scope === 'palette') {
            $doc['palettes'][$profile] = $tokens['palettes'][$profile];
        } elseif ($scope === 'radius') {
            $doc['radius'] = 16;
        } elseif ($scope === 'textScale') {
            $doc['textScale'] = 100;
        } elseif ($scope === 'tagline') {
            $doc['tagline'] = $defaults['tagline'];
        } elseif ($scope === 'icon') {
            $doc['icon'] = $defaults['icon'];
        } elseif ($scope === 'assets') {
            $doc['assets'] = $defaults['assets'];
        }
        $doc = m2ValidateDesignDocument($doc);
        if (encode($doc) === $oldEncoded) {
            return ['id' => $id, 'revision' => $expectedRevision, 'body' => $doc, 'unchanged' => true];
        }
        $newRevision = $expectedRevision + 1;
        $now = time();
        $body = encode($doc);
        if (strlen($body) > FEED_MAX_BYTES) throw new InvalidArgumentException(m2L('مستند الثيم يتجاوز الحد.', 'Theme document exceeds the size limit.'));
        $db->prepare("UPDATE m2_theme_documents SET name_ar=?, name_en=?, base_profile=?, body=?, revision=?, updated_at=?, updated_by=? WHERE id=?")
            ->execute([$doc['name']['ar'], $doc['name']['en'], $doc['baseProfile'], $body, $newRevision, $now, m2Actor($user), $id]);
        $db->prepare('INSERT INTO m2_theme_revisions(theme_id, revision, body, actor, at, reason) VALUES(?,?,?,?,?,?)')
            ->execute([$id, $newRevision, $body, m2Actor($user), $now, mb_substr('reset ' . $scope . ($profile !== '' ? ':' . $profile : '') . ($reason !== '' ? '; ' . $reason : ''), 0, 200)]);
        m2Event($db, m2Actor($user), 'm2.theme.reset', 'design_theme', $id,
            'scope=' . $scope . ($profile !== '' ? ';profile=' . $profile : '') . ';revision=' . $newRevision, 'success', $newRevision);
        return ['id' => $id, 'revision' => $newRevision, 'body' => $doc, 'unchanged' => false];
    });
}
