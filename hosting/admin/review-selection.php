<?php
declare(strict_types=1);

require_once __DIR__ . '/m1-publish-m4.php';

/** Bind the whole release to what the owner saw, including earlier decisions and settings. */
function reviewJourneyStamp(PDO $db, string $id): string
{
    $entry = jrnDefinition($db, $id) ?? throw new InvalidArgumentException('الرحلة غير موجودة.');
    $events = $db->prepare('SELECT MAX(id) FROM journey_events WHERE journey_id = ?');
    $events->execute([$id]);
    return hash('sha256', catalogJson([$entry, jrnSessionHeads($db, $id), jrnLatestDecisions($db, $id, 'session'),
        jrnMediaRows($db, $id), jrnLatestDecisions($db, $id, 'media'), jrnSettings($db, $id), $events->fetchColumn()]));
}

/**
 * All selected approvals and the optional release belong to one transaction. A publication is the owner's live decision,
 * so it needs [$gate]: the M4-PRE check, called first thing inside the transaction (before anything is written) with the
 * journey id; it throws unless a matching single-use confirmation is consumed there. Approving only needs no gate.
 */
function reviewJourneySelection(PDO $db, string $id, array $selected, string $stamp, string $note, bool $publish, string $actor, ?callable $gate = null): string
{
    if (!jrnAdminEnabled() || !jrnIsId($id) || ($publish && $id === JRN_TAFSIR_ID) || mb_strlen($note) > JRN_MAX_NOTE) {
        throw new InvalidArgumentException('راجع الرحلة والملاحظة قبل المتابعة.');
    }
    if ($publish && $gate === null) throw new InvalidArgumentException('نشر الرحلة يحتاج معاينة وتأكيدًا مرتبطًا بها. اعرض المعاينة أولًا.');
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($publish) $gate($db, $id);
        $message = reviewJourneySelectionLocked($db, $id, $selected, $stamp, $note, $publish, $actor);
        $db->exec('COMMIT');
        return $message;
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}

/** The body of the above, for a caller that already holds the write transaction (the queue's preview trial). */
function reviewJourneySelectionLocked(PDO $db, string $id, array $selected, string $stamp, string $note, bool $publish, string $actor): string
{
    {
        if (!hash_equals(reviewJourneyStamp($db, $id), $stamp)) throw new InvalidArgumentException('تغيّرت الرحلة. حدّث الصفحة وراجع النسخة الجديدة.');
        $entry = jrnDefinition($db, $id);
        $sessions = jrnSessions($entry['definition']);
        $heads = jrnSessionHeads($db, $id);
        $reviews = jrnLatestDecisions($db, $id, 'session');
        $write = $db->prepare("INSERT INTO journey_reviews(journey_id,target,target_id,revision,body_hash,decision,note,reviewer,decided_at)
            VALUES (?, 'session', ?, ?, ?, 'approved', ?, ?, ?)");
        foreach ($selected as $key) {
            $head = $heads[$key] ?? null;
            if (!$head || !isset($sessions[$key]) || jrnReviewState($reviews[$key] ?? null, $head['hash']) === 'approved') {
                throw new InvalidArgumentException('جلسة غير متاحة للاعتماد.');
            }
            $write->execute([$id, $key, $head['revision'], $head['hash'], $note, $actor, time()]);
        }
        if ($selected) jrnEvent($db, $id, 'review_selected', ['sessions' => $selected], $actor);
        if ($publish) {
            if (array_diff_key($heads, $sessions) || array_diff_key($sessions, $heads)) {
                throw new InvalidArgumentException('لا تتطابق الجلسات مع تعريف الرحلة.');
            }
            foreach (jrnSessionRows($db, $id) as $row) {
                if ($row['review'] !== 'approved') throw new InvalidArgumentException('النشر يتطلب اعتماد كل الجلسات. استخدم «اعتماد المحدد» لحفظ جزء منها. لم يُحفظ أي تغيير.');
            }
            try {
                jrnReleaseLocked($db, $id, $entry['revision'], $actor);
            } catch (InvalidArgumentException $error) {
                throw new InvalidArgumentException('لم يتم النشر. راجع المراجع والوسائط وتقرير الجاهزية في إدارة الرحلة.', 0, $error);
            }
            // Until the owner makes an explicit availability choice (M4-J1/J2), publishing keeps its older behaviour and
            // also switches the journey on and shows it on Home. After one, publishing leaves those choices alone.
            $settings = jrnSettings($db, $id);
            $explicit = $settings['explicit'] === true;
            $stored = array_intersect_key($settings, JRN_SETTINGS_DEFAULT + JRN_CONTROL_EXTRA);
            jrnWriteSettingsLocked($db, $id, jrnSettingsBody($id, ($explicit ? [] : ['enabled' => true, 'homeVisible' => true]) + $stored), $actor);
        }
        return $publish ? ($explicit ? 'نُشرت الرحلة. بقيت خيارات التفعيل والظهور كما اخترتها.' : 'نُشرت الرحلة وفُعّل ظهورها في الرئيسية.') : 'تم اعتماد الجلسات المحددة دون نشر. العدد ' . count($selected);
    }
}

/** Resolve once per distinct endpoint in this page/transaction. Saved import
 * blockers about publication can be stale. Other blockers stay mandatory. */
function reviewRelationGate(PDO $db, array $row, array &$cache): array
{
    $hard = array_diff($row['blockers'], ['the source is not published', 'the target is not published']);
    if ($hard) return ['blocked' => true, 'reason' => 'مانع في بيانات العلاقة أو أدلتها. راجع تفاصيلها.'];
    $reasons = [];
    foreach (['source' => 'المصدر', 'target' => 'الهدف'] as $end => $label) {
        $id = $row[$end . 'Id'];
        $type = $row[$end . 'Type'];
        $revision = $row[$end . 'Revision'];
        $key = catalogJson([$type, $id, $revision]);
        if (!isset($cache[$key])) {
            $result = catalogResolveOne($db, $id, $type, $revision, true);
            $cache[$key] = $result['success'] ? 'OK' : $result['code'];
        }
        $code = $cache[$key];
        if ($code === 'OK') continue;
        if ($code !== 'UNPUBLISHED') {
            return ['blocked' => true, 'reason' => "$label $id " . ($code === 'REVISION_MISMATCH' ? 'تغيّرت نسخته' : 'غير متاح أو غير محدد')];
        }
        $reasons[] = "$label $id غير منشور";
    }
    return ['blocked' => false, 'reason' => implode('، ', $reasons)];
}

/** Verify the endpoints and selected versions under the same lock as publication. */
function reviewRelationshipSelection(PDO $db, array $selected, bool $publish, string $actor, string $note): string
{
    return nestedTx($db, static function () use ($db, $selected, $publish, $actor, $note): string {
        $now = time();
        catalogCacheClear($db);
        $cache = $waiting = [];
        $published = $approved = 0;
        $update = $db->prepare("UPDATE relationship_records SET scientific_review_status='approved', editorial_status=?,
            publication_status=?, blockers=?, revision=revision+1, updated_by=?, updated_at=? WHERE id=? AND revision=? AND publication_status='draft'");
        $decision = $db->prepare("INSERT INTO relationship_reviews(relationship_id,revision,decision,note,reviewer,at) VALUES (?,?,'approved',?,?,?)");
        $history = $db->prepare('INSERT INTO relationship_revisions(relationship_id,revision,body,actor,at,reason) VALUES (?,?,?,?,?,?)');
        foreach ($selected as $value) {
            [$id, $revision] = array_pad(explode('|', $value, 2), 2, '');
            $row = relationshipRow($db, $id);
            if (!$row || $row['publicationStatus'] !== 'draft' || (string) $row['revision'] !== $revision) {
                throw new InvalidArgumentException("تغيّرت العلاقة أو عليها مانع. لم يُحفظ أي تغيير. $id");
            }
            $gate = reviewRelationGate($db, $row, $cache);
            if ($gate['blocked']) throw new InvalidArgumentException("مانع للعلاقة $id — " . $gate['reason'] . '. لم يُحفظ أي تغيير.');
            $ready = $gate['reason'] === '';
            // A staged replacement goes live only by finalizing it, which archives the old record in the same step.
            $staged = relationshipRemediationLock($db, $id) === 'staged_replacement';
            $release = $publish && $ready && !$staged;
            if (!$ready) $waiting[] = "$id — " . $gate['reason'];
            elseif ($staged && $publish) $waiting[] = "$id — بديل مجهّز: انشره من شاشة إصلاح العلاقة";
            if (!$release && $row['scientificReviewStatus'] === 'approved') continue;
            $update->execute([$release ? 'published' : 'approved', $release ? 'published' : 'draft',
                $ready ? '[]' : catalogJson($row['blockers']), $actor, $now, $id, $revision]);
            if ($update->rowCount() !== 1) throw new InvalidArgumentException('تغيّرت العلاقة. حدّث الصفحة.');
            if ($row['scientificReviewStatus'] !== 'approved') {
                $decision->execute([$id, $revision, $note, $actor, $now]);
                $approved++;
            }
            if ($release) $published++;
            $history->execute([$id, $row['revision'] + 1, catalogJson(relationshipRow($db, $id)), $actor, $now,
                $release ? 'review queue publication' : 'review queue approval']);
        }
        relationshipCacheClear($db);
        return "اعتمادات جديدة {$approved}، نُشر $published." . (!$waiting ? '' :
            ' بانتظار نشر الطرف غير المتاح (' . count($waiting) . '). ' . implode('؛ ', array_slice($waiting, 0, 3))
            . '. بعد نشر الطرف، حدّد العلاقة وانشرها من جديد.');
    });
}

/** The queue is only another way to select: publishing from it passes the same gate as the domain's own page. */
function reviewSelectionGate(string $kind, array $selected, callable $work): array
{
    $ids = array_map(static fn (string $value): string => explode('|', $value, 2)[0], $selected);
    return match ($kind) {
        'fiqh' => m1FiqhSpec('review_selected', 'bulk', [$kind, $selected], static fn (PDO $db): array => $ids, $work),
        'tafsir' => m1TafsirSpec('review_selected', 'publish', [$kind, $selected], array_map(static fn (string $value): array => array_pad(explode('|', $value, 2), 2, ''), $selected), $work),
        'relations' => m1RelationshipSpec('review_selected', 'bulk', [$kind, $selected], $ids, $work),
    };
}

/** The checks every queue decision shares; the preview and the decision itself both start here. */
function reviewSelectionPrepare(array $user, array $post): array
{
    if (($user['role'] ?? '') !== 'owner' || ($post['confirmed'] ?? '') !== 'yes') throw new InvalidArgumentException('يلزم تأكيد المالك.');
    $kind = $post['kind'] ?? '';
    $selected = $post['picked'] ?? [];
    $note = $post['note'] ?? '';
    $mode = $post['decision'] ?? '';
    $publish = $mode === 'publish';
    if (!is_string($kind) || !is_array($selected) || !array_is_list($selected) || count($selected) > 500
        || !is_string($note) || mb_strlen($note) > 2000 || !in_array($mode, ['approve', 'publish'], true)
        || (!$selected && !($publish && $kind === 'journey'))) throw new InvalidArgumentException('حدّد ما تريد أولًا.');
    foreach ($selected as $item) {
        if (!is_string($item) || $item === '' || strlen($item) > 512) throw new InvalidArgumentException('اختيار غير صالح.');
    }
    if (count(array_unique($selected)) !== count($selected)) throw new InvalidArgumentException('تكرّر اختيار عنصر.');
    // The queue is another entry point to the same domain permissions.
    if (getenv('MADAR_M1') === '1') {
        $required = match ($kind) {
            'academy' => ['academy_publish'],
            'fiqh' => ['fiqh_publish', 'fiqh_publish_bulk'],
            'relations' => $publish ? ['relationship_review','relationship_bulk_publish'] : ['relationship_review'],
            'tafsir' => ['tafsir_publish'],
            'journey' => $publish ? ['jrn_review','jrn_release'] : ['jrn_review'],
            'hadith' => ['review_selected'],
            default => throw new InvalidArgumentException('نوع غير مدعوم.'),
        };
        if (array_intersect([...$required,'review_selected'], $user['denied'] ?? [])) {
            throw new InvalidArgumentException('صلاحيات الحساب لا تسمح بهذا القرار.');
        }
    }
    return [$kind, $selected, $note, $mode, $publish, 'user:' . (int) $user['id']];
}

function reviewSelection(PDO $db, array $user, array $post): string
{
    [$kind, $selected, $note, $mode, $publish, $actor] = reviewSelectionPrepare($user, $post);
    require_once __DIR__ . '/review-queue-m4.php';
    if ($publish && in_array($kind, ['fiqh', 'tafsir', 'relations'], true) && !m1PublishActive()) {
        return m1PublishRun($db, $user, reviewSelectionGate($kind, $selected, static fn (PDO $db): string => reviewSelection($db, $user, $post)), $post);
    }
    if ($kind === 'journey' && is_string($post['journey'] ?? null) && is_string($post['stamp'] ?? null)) {
        // Approving is not a live change. Publishing is: it goes through the M4-PRE preview and its single-use confirmation.
        if (!$publish) return reviewJourneySelection($db, $post['journey'], $selected, $post['stamp'], trim($note), false, $actor);
        return reviewQueueJourneyConfirm($db, $user, $post['journey'], $selected, $post['stamp'], trim($note), is_string($post['m4_token'] ?? null) ? $post['m4_token'] : '');
    }
    if ($kind === 'relations') return reviewRelationshipSelection($db, $selected, $publish, $actor, trim($note));
    if ($kind === 'academy' && $publish) return reviewQueueAcademyConfirm($db, $user, $selected, is_string($post['m4_token'] ?? null) ? $post['m4_token'] : '');
    if ($kind === 'fiqh' && $publish) {
        $items = [];
        foreach ($selected as $value) {
            if (!preg_match('/^([a-z0-9_-]+)\|(\d+)\|(\d+)$/D', $value, $m)) throw new InvalidArgumentException('مسألة غير صالحة.');
            $items[] = ['id' => $m[1], 'revision' => (int) $m[2], 'event' => (int) $m[3]];
        }
        $result = fiqhPublishBulk($db, (int) $user['id'], $items);
        return 'نُشر من المسائل ' . count($result['published']) . '، وتُخطّي ' . count($result['skipped']);
    }
    if (($kind === 'tafsir' && $publish) || ($kind === 'hadith' && !$publish)) {
        $done = 0;
        $skipped = [];
        foreach ($selected as $value) {
            [$id, $rev] = array_pad(explode('|', $value, 2), 2, '');
            try {
                if ($kind === 'tafsir') {
                    $row = tafsirVersion($db, $id, $rev);
                    if (($row['status'] ?? '') !== 'review') throw new InvalidArgumentException();
                    [$root, $publicRoot] = m1TafsirRoots();
                    tafsirPublish($db, $user, $id, $rev, $root, $publicRoot);
                } else {
                    if (!ctype_digit($rev)) throw new InvalidArgumentException();
                    hadithQueueApprove($db, $user, $id, (int) $rev, $note);
                }
                $done++;
            } catch (InvalidArgumentException|RuntimeException $e) {
                $skipped[] = $id;
            }
        }
        return ($publish ? 'نُشر من التفاسير ' : 'اعتُمد من الملاحظات دون نشر الحديث ') . $done
            . ($skipped ? '، راجع العناصر التي تعذّر تنفيذها في القسم ' . implode('، ', $skipped) : '');
    }
    throw new InvalidArgumentException('هذا القرار غير متاح لهذا القسم.');
}
