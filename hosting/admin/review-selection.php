<?php
declare(strict_types=1);

/** Bind the whole release to what the owner saw, including earlier decisions and settings. */
function reviewJourneyStamp(PDO $db, string $id): string
{
    $entry = jrnDefinition($db, $id) ?? throw new InvalidArgumentException('الرحلة غير موجودة.');
    $events = $db->prepare('SELECT MAX(id) FROM journey_events WHERE journey_id = ?');
    $events->execute([$id]);
    return hash('sha256', catalogJson([$entry, jrnSessionHeads($db, $id), jrnLatestDecisions($db, $id, 'session'),
        jrnMediaRows($db, $id), jrnLatestDecisions($db, $id, 'media'), jrnSettings($db, $id), $events->fetchColumn()]));
}

/** All selected approvals and the optional release belong to one transaction. */
function reviewJourneySelection(PDO $db, string $id, array $selected, string $stamp, string $note, bool $publish, string $actor): string
{
    if (!jrnAdminEnabled() || !jrnIsId($id) || ($publish && $id === JRN_TAFSIR_ID) || mb_strlen($note) > JRN_MAX_NOTE) {
        throw new InvalidArgumentException('راجع الرحلة والملاحظة قبل المتابعة.');
    }
    $db->exec('BEGIN IMMEDIATE');
    try {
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
            $settings = array_intersect_key(jrnSettings($db, $id), JRN_SETTINGS_DEFAULT);
            jrnWriteSettingsLocked($db, $id, ['enabled' => true, 'homeVisible' => true] + $settings, $actor);
        }
        $db->exec('COMMIT');
        return $publish ? 'نُشرت الرحلة وفُعّل ظهورها في الرئيسية.' : 'تم اعتماد الجلسات المحددة دون نشر. العدد ' . count($selected);
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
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
    $db->exec('BEGIN IMMEDIATE');
    try {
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
        $db->exec('COMMIT');
        relationshipCacheClear($db);
        return "اعتمادات جديدة {$approved}، نُشر $published." . (!$waiting ? '' :
            ' بانتظار نشر الطرف غير المتاح (' . count($waiting) . '). ' . implode('؛ ', array_slice($waiting, 0, 3))
            . '. بعد نشر الطرف، حدّد العلاقة وانشرها من جديد.');
    } catch (Throwable $e) {
        catalogRollback($db);
        throw $e;
    }
}

function reviewSelection(PDO $db, array $user, array $post): string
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
    $actor = 'user:' . (int) $user['id'];
    if ($kind === 'journey' && is_string($post['journey'] ?? null) && is_string($post['stamp'] ?? null)) {
        return reviewJourneySelection($db, $post['journey'], $selected, $post['stamp'], trim($note), $publish, $actor);
    }
    if ($kind === 'relations') return reviewRelationshipSelection($db, $selected, $publish, $actor, trim($note));
    if ($kind === 'academy' && $publish) {
        $result = academyPublishLessons($db, $user, $selected);
        return 'نُشرت الدروس بمكوّناتها. عدد الدروس ' . $result['lessons'];
    }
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
                    tafsirPublish($db, $user, $id, $rev);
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
