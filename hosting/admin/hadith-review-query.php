<?php
declare(strict_types=1);

/*
 * Reading editorial reviews: filtered lists with cursor pagination, one review in full, statistics, coverage and exports.
 * Everything here is read-only and staff-only (dashboard, authorised MCP key); reviews are in no public feed or package.
 */

/**
 * Filters from a request, checked. Unknown keys are refused, values must be from their lists.
 *
 * @return array<string, string>
 */
function hadithReviewFilters(array $in): array
{
    $allowed = ['bookId', 'hadithId', 'hadithNumber', 'category', 'language', 'issueType', 'severity', 'status', 'rightsStatus', 'groupId', 'query'];
    if (array_diff(array_keys($in), $allowed) !== []) throw new InvalidArgumentException('Unknown filter: ' . implode(', ', array_slice(array_diff(array_keys($in), $allowed), 0, 3)));
    $lists = ['category' => HADITH_REVIEW_CATEGORIES, 'language' => HADITH_REVIEW_LANGUAGES, 'issueType' => HADITH_REVIEW_ISSUES, 'severity' => HADITH_REVIEW_SEVERITIES,
        'status' => HADITH_REVIEW_STATUSES, 'rightsStatus' => HADITH_REVIEW_RIGHTS];
    $out = [];
    foreach ($in as $key => $value) {
        if ($value === null || $value === '') continue;
        if (!is_string($value)) throw new InvalidArgumentException($key . ': text expected');
        if (isset($lists[$key]) && !in_array($value, $lists[$key], true)) throw new InvalidArgumentException($key . ': one of ' . implode(', ', $lists[$key]));
        if (in_array($key, ['bookId', 'groupId'], true) && !hadithId($value)) throw new InvalidArgumentException($key . ': invalid id');
        if ($key === 'hadithId' && !hadithStableId($value)) throw new InvalidArgumentException('hadithId: a stable id');
        if ($key === 'hadithNumber' && mb_strlen($value) > 40) throw new InvalidArgumentException('hadithNumber: at most 40 characters');
        if ($key === 'query' && mb_strlen($value) > 100) throw new InvalidArgumentException('query: at most 100 characters');
        $out[$key] = $value;
    }
    return $out;
}

/** @return array{0: string, 1: list<mixed>} */
function hadithReviewWhere(array $f, ?int $after = null, array $skip = []): array
{
    $where = [];
    $params = [];
    $columns = ['hadithId' => 'r.hadith_id', 'category' => 'r.category', 'language' => 'r.language', 'issueType' => 'r.issue_type', 'severity' => 'r.severity',
        'status' => 'r.status', 'rightsStatus' => 'r.rights_status', 'groupId' => 'r.group_id'];
    foreach ($columns as $key => $column) {
        if (isset($f[$key]) && !in_array($key, $skip, true)) {
            $where[] = $column . ' = ?';
            $params[] = $f[$key];
        }
    }
    if (isset($f['bookId']) || isset($f['hadithNumber'])) {
        // A hadith may sit in a book more than once (editions); IN keeps every review once and starts from the book's index.
        $sql = 'r.hadith_id IN (SELECT e.stable_id FROM hadith_entry_index e WHERE 1 = 1';
        if (isset($f['bookId'])) { $sql .= ' AND e.book_id = ?'; $params[] = $f['bookId']; }
        if (isset($f['hadithNumber'])) { $sql .= ' AND e.number = ?'; $params[] = $f['hadithNumber']; }
        $where[] = $sql . ')';
    }
    if (isset($f['query'])) {
        $like = '%' . strtr($f['query'], ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        $where[] = "(r.hadith_id LIKE ? ESCAPE '\\' OR r.id LIKE ? ESCAPE '\\' OR r.original_excerpt LIKE ? ESCAPE '\\' OR r.suggested_ar LIKE ? ESCAPE '\\' OR r.suggested_en LIKE ? ESCAPE '\\')";
        array_push($params, $like, $like, $like, $like, $like);
    }
    if ($after !== null && $after > 0) {
        $where[] = 'r.seq > ?';
        $params[] = $after;
    }
    return [$where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $params];
}

/** A row as the lists show it: what identifies and classifies the review, without the long texts. */
function hadithReviewSummaryRow(array $r): array
{
    return ['id' => $r['id'], 'hadithId' => $r['hadith_id'], 'fieldPath' => $r['field_path'], 'language' => $r['language'], 'category' => $r['category'],
        'issueType' => $r['issue_type'], 'nature' => hadithReviewNature((string) $r['issue_type']), 'severity' => $r['severity'], 'status' => $r['status'],
        'rightsStatus' => $r['rights_status'], 'reviewRevision' => (int) $r['review_revision'], 'sourceRevision' => (int) $r['source_revision'], 'groupId' => $r['group_id'],
        'originalExcerpt' => $r['original_excerpt'], 'hasSuggestion' => $r['suggested_ar'] !== '' || $r['suggested_en'] !== '', 'aligned' => $r['alignment'] !== null,
        'createdAt' => (int) $r['created_at'], 'updatedAt' => (int) $r['updated_at'], 'createdBy' => $r['created_by']];
}

/**
 * One page of reviews, oldest first, after a cursor (the `seq` of the last one seen). Never loads more than one page.
 *
 * @return array{items: list<array<string, mixed>>, nextCursor: ?int}
 */
function hadithReviewList(PDO $db, array $filters, int $limit, int $after = 0): array
{
    hadithReviewMigrate($db);
    if ($limit < 1 || $limit > HADITH_REVIEW_LIST_MAX) throw new InvalidArgumentException('limit: 1–' . HADITH_REVIEW_LIST_MAX);
    if ($after < 0) throw new InvalidArgumentException('cursor: invalid');
    [$where, $params] = hadithReviewWhere($filters, $after);
    $q = $db->prepare('SELECT r.* FROM hadith_reviews r' . $where . ' ORDER BY r.seq ASC LIMIT ' . ($limit + 1));
    $q->execute($params);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    return ['items' => array_map('hadithReviewSummaryRow', $rows), 'nextCursor' => $more && $rows !== [] ? (int) end($rows)['seq'] : null];
}

/** Counts by one dimension for the same filters (the grouped dimension itself is not filtered, so the spread stays visible). */
function hadithReviewCounts(PDO $db, array $filters, string $dimension): array
{
    $columns = ['status' => 'r.status', 'severity' => 'r.severity', 'category' => 'r.category', 'language' => 'r.language', 'issueType' => 'r.issue_type', 'rightsStatus' => 'r.rights_status'];
    if (!isset($columns[$dimension])) throw new InvalidArgumentException('Unknown dimension');
    [$where, $params] = hadithReviewWhere($filters, null, [$dimension]);
    $q = $db->prepare('SELECT ' . $columns[$dimension] . ' AS k, COUNT(*) AS n FROM hadith_reviews r' . $where . ' GROUP BY k ORDER BY k');
    $q->execute($params);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $out[(string) $row['k']] = (int) $row['n'];
    return $out;
}

function hadithReviewStats(PDO $db, array $filters): array
{
    hadithReviewMigrate($db);
    $stats = [];
    foreach (['status', 'severity', 'category', 'language', 'issueType', 'rightsStatus'] as $dimension) $stats[$dimension] = hadithReviewCounts($db, $filters, $dimension);
    $stats['total'] = array_sum($stats['status']);
    return $stats;
}

/** One review in full, with its history and whether its target is still what it was written about. */
function hadithReviewDetail(PDO $db, string $id, int $historyLimit = 30, bool $historyValues = true): array
{
    hadithReviewMigrate($db);
    $row = hadithReviewRow($db, $id) ?? throw new InvalidArgumentException('Review "' . $id . '" not found');
    $hadith = hadithItem($db, 'hadith', (string) $row['hadith_id']);
    $state = hadithReviewTargetCurrent($db, $row);
    $source = $row['source_id'] === null ? null : hadithLatestBody($db, 'source', (string) $row['source_id']);
    return hadithReviewSummaryRow($row) + [
        'originalHash' => $row['original_hash'], 'suggestedText' => ['ar' => $row['suggested_ar'], 'en' => $row['suggested_en']],
        'reason' => ['ar' => $row['reason_ar'], 'en' => $row['reason_en']], 'references' => json_decode((string) $row['refs'], true) ?: [],
        'sourceId' => $row['source_id'], 'source' => $source === null ? null : ['id' => $source['id'], 'redistribution' => $source['redistribution'], 'modification' => $source['modification']],
        'alignment' => $row['alignment'] === null ? null : json_decode((string) $row['alignment'], true), 'resolutionNote' => $row['resolution_note'],
        'reviewedAt' => $row['reviewed_at'] === null ? null : (int) $row['reviewed_at'], 'reviewedBy' => $row['reviewed_by'],
        'hadith' => ['revision' => $hadith === null ? null : (int) $hadith['revision'], 'status' => $hadith['status'] ?? null],
        'target' => ['current' => $state['current'], 'currentHash' => $state['resolved']['hash'], 'path' => $state['resolved']['path'], 'moved' => $state['resolved']['moved']],
        'stale' => $row['status'] === 'stale' || (!$state['current'] && in_array($row['status'], HADITH_REVIEW_LIVE, true)),
        'targetChangedSinceDecision' => !$state['current'] && in_array($row['status'], ['approved', 'resolved', 'stale'], true),
        'rightsBasisCurrent' => $row['rights_status'] !== 'permitted' || ($state['current'] && $row['rights_basis'] === hadithReviewRightsBasis(hadithReviewAuthored($row), hadithSources($db))),
        'history' => array_map(static function (array $h) use ($historyValues): array {
            if ($historyValues) return $h;
            // Without the stored values (a compact answer): which authored fields differ is still said.
            $changed = is_array($h['before']) && is_array($h['after']) ? array_keys(array_filter($h['after'], static fn (mixed $v, string $k): bool => ($h['before'][$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH)) : [];
            unset($h['before'], $h['after']);
            return $h + ['changedFields' => $changed];
        }, hadithReviewHistory($db, $id, $historyLimit)),
    ];
}

/** A condition limiting a column of hadith ids to the hadiths of one book (each once, however many editions of it the book holds). */
function hadithReviewBookCondition(PDO $db, string $column, ?string $bookId): string
{
    return $bookId === null ? '' : ' AND ' . $column . ' IN (SELECT DISTINCT stable_id FROM hadith_entry_index WHERE book_id = ' . $db->quote($bookId) . ')';
}

/** How many rows whose stored flag cannot be trusted (the hadith moved on without the detector) are checked precisely in one coverage call. */
const HADITH_REVIEW_DRIFT_CHECK = 2000;

/**
 * How much of the encyclopedia has been looked at, kept apart on purpose:
 *   observations  - reviews that exist (a hadith with one review is NOT "reviewed");
 *   inspection    - fields recorded as inspected, counted only while the content is still the one that was looked at (an earlier look at
 *                   content that has since changed is kept but reported as stale, and one field changing does not cancel another);
 *   humanApproval - hadiths with a review a person approved or resolved, counted only while its target is still the reviewed content.
 *
 * Counts come from flags kept up to date whenever a hadith is saved, so a request never rereads the hadiths. A row whose hadith has a newer
 * revision than the one the flag was set for (a change that bypassed the detector) is checked against the hadith itself, up to a bound.
 */
function hadithReviewCoverage(PDO $db, ?string $bookId = null): array
{
    hadithReviewMigrate($db);
    if ($bookId !== null && !hadithId($bookId)) throw new InvalidArgumentException('bookId: invalid id');
    $scalar = static fn (string $sql): int => (int) $db->query($sql)->fetchColumn();
    $inBook = static fn (string $column): string => hadithReviewBookCondition($db, $column, $bookId);
    $total = $bookId === null ? $scalar("SELECT COUNT(*) FROM hadith_items WHERE kind = 'hadith'")
        : $scalar('SELECT COUNT(DISTINCT stable_id) FROM hadith_entry_index WHERE book_id = ' . $db->quote($bookId));
    $with = $scalar('SELECT COUNT(DISTINCT r.hadith_id) FROM hadith_reviews r WHERE 1 = 1' . $inBook('r.hadith_id'));
    $group = static function (string $column) use ($db, $inBook): array {
        $out = [];
        foreach ($db->query('SELECT r.' . $column . ' AS k, COUNT(*) AS n FROM hadith_reviews r WHERE 1 = 1' . $inBook('r.hadith_id') . ' GROUP BY k ORDER BY k')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['k']] = (int) $row['n'];
        }
        return $out;
    };
    $count = static fn (string $where): int => $scalar('SELECT COUNT(*) FROM hadith_reviews r WHERE ' . $where . $inBook('r.hadith_id'));
    $status = $group('status');

    // Inspection: current by the flag, stale by the flag, and rows to check against the hadith.
    $ins = "FROM hadith_review_inspections i JOIN hadith_items hi ON hi.kind = 'hadith' AND hi.id = i.hadith_id WHERE 1 = 1" . $inBook('i.hadith_id');
    $fieldsCurrent = $scalar('SELECT COUNT(*) ' . $ins . ' AND i.current = 1 AND i.hadith_revision = hi.revision');
    $hadithsCurrent = $scalar('SELECT COUNT(DISTINCT i.hadith_id) ' . $ins . ' AND i.current = 1 AND i.hadith_revision = hi.revision');
    $fieldsStale = $scalar('SELECT COUNT(*) ' . $ins . ' AND i.current = 0');
    $records = $scalar('SELECT COUNT(*) ' . $ins);
    $bodies = [];
    $body = static function (string $id) use ($db, &$bodies): array {
        return $bodies[$id] ??= (hadithLatestBody($db, 'hadith', $id) ?? []);
    };
    // The bound limits how many are checked against the hadith, not how many are counted: the rest are counted exactly and reported as unverified.
    $driftWhere = $ins . ' AND i.current = 1 AND i.hadith_revision <> hi.revision';
    $driftTotal = $scalar('SELECT COUNT(*) ' . $driftWhere);
    $drift = $db->query('SELECT i.hadith_id, i.field_path, i.content_hash ' . $driftWhere . ' ORDER BY i.hadith_id, i.field_path, i.content_hash LIMIT ' . HADITH_REVIEW_DRIFT_CHECK)->fetchAll(PDO::FETCH_ASSOC);
    $unverified = max(0, $driftTotal - count($drift));
    $driftCurrent = [];
    foreach ($drift as $row) {
        $resolved = hadithReviewResolve($body($row['hadith_id']), (string) $row['field_path'], null);
        if ($resolved['ok'] && $resolved['hash'] === $row['content_hash']) {
            $fieldsCurrent++;
            $driftCurrent[$row['hadith_id']] = true;
        } else {
            $fieldsStale++;
        }
    }
    $already = [];
    if ($driftCurrent !== []) {
        $marks = implode(',', array_fill(0, count($driftCurrent), '?'));
        $q = $db->prepare('SELECT DISTINCT i.hadith_id ' . $ins . ' AND i.current = 1 AND i.hadith_revision = hi.revision AND i.hadith_id IN (' . $marks . ')');
        $q->execute(array_keys($driftCurrent));
        $already = array_flip($q->fetchAll(PDO::FETCH_COLUMN));
    }
    $hadithsInspected = $hadithsCurrent + count(array_diff_key($driftCurrent, $already));

    // Human approval: only while the reviewed content is still the current content.
    $appr = "FROM hadith_reviews r JOIN hadith_items hi ON hi.kind = 'hadith' AND hi.id = r.hadith_id WHERE r.status IN ('approved','resolved')" . $inBook('r.hadith_id');
    $approvedHadiths = [];
    foreach ($db->query('SELECT DISTINCT r.hadith_id ' . $appr . ' AND r.target_current = 1 AND r.checked_revision = hi.revision')->fetchAll(PDO::FETCH_COLUMN) as $id) $approvedHadiths[$id] = true;
    $changed = $scalar('SELECT COUNT(*) ' . $appr . ' AND r.target_current = 0 AND r.checked_revision = hi.revision');
    $driftReviewWhere = $appr . ' AND r.checked_revision <> hi.revision';
    $driftReviewTotal = $scalar('SELECT COUNT(*) ' . $driftReviewWhere);
    $driftReviews = $db->query('SELECT r.* ' . $driftReviewWhere . ' ORDER BY r.seq LIMIT ' . HADITH_REVIEW_DRIFT_CHECK)->fetchAll(PDO::FETCH_ASSOC);
    $unverifiedReviews = max(0, $driftReviewTotal - count($driftReviews));
    foreach ($driftReviews as $row) {
        if (hadithReviewTargetsCurrent($row, $body((string) $row['hadith_id']))) $approvedHadiths[$row['hadith_id']] = true;
        else $changed++;
    }

    $out = [
        'scope' => $bookId === null ? 'all' : 'book:' . $bookId,
        'hadiths' => ['total' => $total, 'withReviews' => $with, 'withoutReviews' => max(0, $total - $with)],
        'observations' => ['reviews' => array_sum($status), 'byStatus' => $status, 'byCategory' => $group('category'), 'byLanguage' => $group('language'),
            'bySeverity' => $group('severity'), 'draft' => $status['draft'] ?? 0, 'approved' => $status['approved'] ?? 0, 'rejected' => $status['rejected'] ?? 0,
            'stale' => $status['stale'] ?? 0, 'unresolvedCritical' => $count("r.severity = 'critical' AND r.status NOT IN ('resolved','rejected')"),
            'rightsPending' => $count("r.rights_status = 'pending' AND r.status NOT IN ('resolved','rejected')")],
        'inspection' => ['hadithsInspected' => $hadithsInspected, 'fieldsInspected' => $fieldsCurrent, 'fieldsStale' => $fieldsStale, 'recordsKept' => $records, 'unverified' => $unverified],
        'humanApproval' => ['hadithsWithApprovedReviews' => count($approvedHadiths), 'approvedOrResolvedButTargetChanged' => $changed, 'unverified' => $unverifiedReviews],
        'note' => 'A hadith with a review is not review-complete. Observations, inspection (fields looked at, counted while the content is still the one that was looked at) and human approval (counted while the reviewed content is still current) are separate; stale reviews and inspections no longer describe the current text and are kept for the record.',
    ];
    if ($bookId === null) {
        $out['perBook'] = [];
        foreach ($db->query("SELECT id FROM hadith_items WHERE kind = 'book' ORDER BY sort_order, id LIMIT 200")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $q = $db->prepare('SELECT COUNT(*) AS reviews, COUNT(DISTINCT r.hadith_id) AS hadiths FROM hadith_reviews r WHERE r.hadith_id IN (SELECT DISTINCT stable_id FROM hadith_entry_index WHERE book_id = ?)');
            $q->execute([$id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            $hadiths = $db->prepare('SELECT COUNT(DISTINCT stable_id) FROM hadith_entry_index WHERE book_id = ?');
            $hadiths->execute([$id]);
            $out['perBook'][] = ['bookId' => (string) $id, 'hadiths' => (int) $hadiths->fetchColumn(), 'hadithsWithReviews' => (int) $row['hadiths'], 'reviews' => (int) $row['reviews']];
        }
    }
    return $out;
}

/** A cell that a spreadsheet would run as a formula is made inert. */
function hadithReviewCsvCell(mixed $value): string
{
    $text = is_array($value) ? hadithJson($value) : (string) $value;
    if ($text !== '' && strpbrk($text[0], "=+-@\t\r") !== false) $text = "'" . $text;
    return '"' . str_replace('"', '""', $text) . '"';
}

/**
 * One page of the report (up to 1000 reviews, after a cursor) for staff to download.
 *
 * @return array{rows: list<array<string, mixed>>, nextCursor: ?int}
 */
function hadithReviewExportPage(PDO $db, array $filters, int $after, int $limit = 1000): array
{
    hadithReviewMigrate($db);
    if ($limit < 1 || $limit > 1000) throw new InvalidArgumentException('limit: 1–1000');
    [$where, $params] = hadithReviewWhere($filters, $after);
    $q = $db->prepare('SELECT r.* FROM hadith_reviews r' . $where . ' ORDER BY r.seq ASC LIMIT ' . ($limit + 1));
    $q->execute($params);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    return ['rows' => array_map(static fn (array $r): array => hadithReviewSummaryRow($r) + ['originalHash' => $r['original_hash'], 'suggestedText' => ['ar' => $r['suggested_ar'], 'en' => $r['suggested_en']],
        'reason' => ['ar' => $r['reason_ar'], 'en' => $r['reason_en']], 'references' => json_decode((string) $r['refs'], true) ?: [], 'sourceId' => $r['source_id'],
        'resolutionNote' => $r['resolution_note'], 'reviewedBy' => $r['reviewed_by'], 'seq' => (int) $r['seq']], $rows), 'nextCursor' => $more && $rows !== [] ? (int) end($rows)['seq'] : null];
}

function hadithReviewExportCsv(array $rows): string
{
    $head = ['id', 'hadithId', 'fieldPath', 'language', 'category', 'issueType', 'nature', 'severity', 'status', 'rightsStatus', 'reviewRevision', 'sourceRevision', 'groupId',
        'originalExcerpt', 'originalHash', 'suggestedText', 'reason', 'references', 'sourceId', 'resolutionNote', 'createdBy', 'reviewedBy', 'createdAt', 'updatedAt'];
    $lines = [implode(',', array_map('hadithReviewCsvCell', $head))];
    foreach ($rows as $row) $lines[] = implode(',', array_map(static fn (string $k): string => hadithReviewCsvCell($row[$k] ?? ''), $head));
    return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
}

/**
 * The difference between the current text and the suggestion, as safe HTML (deleted words struck, added words marked). It only
 * displays: the original text is never changed. Long texts fall back to showing both without marks.
 */
function hadithReviewDiffHtml(string $old, string $new): string
{
    $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $a = preg_split('/(\s+)/u', $old, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
    $b = preg_split('/(\s+)/u', $new, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
    $n = count($a);
    $m = count($b);
    if ($n * $m > 250000) return '<del>' . $e($old) . '</del> <ins>' . $e($new) . '</ins>';
    $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
    }
    $html = '';
    $i = $j = 0;
    while ($i < $n && $j < $m) {
        if ($a[$i] === $b[$j]) { $html .= $e($a[$i]); $i++; $j++; }
        elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) { $html .= '<del>' . $e($a[$i]) . '</del>'; $i++; }
        else { $html .= '<ins>' . $e($b[$j]) . '</ins>'; $j++; }
    }
    for (; $i < $n; $i++) $html .= '<del>' . $e($a[$i]) . '</del>';
    for (; $j < $m; $j++) $html .= '<ins>' . $e($b[$j]) . '</ins>';
    return $html;
}

/** The review contract: what a client may send, what the system decides, and what no client can do. */
function hadithReviewContract(): array
{
    return [
        'schemaVersion' => HADITH_REVIEW_SCHEMA_VERSION,
        'purpose' => 'Editorial and linguistic observations about hadith fields, kept apart from the hadith. A review never changes the hadith, its revision, its wording, grades, references, editorial note or publication, and is never applied automatically.',
        'categories' => HADITH_REVIEW_CATEGORIES,
        'fieldPaths' => [
            'title.ar|en, text.ar|en, explanation.ar|en, takhrij.ar|en, editorNote.ar|en (the category is title, text, explanation, takhrij, editorial)',
            'narrator.ar|en|id, isnad (category narrator)',
            'benefits, words, gradings, references (a whole list); benefits[i], words[i], gradings[i], references[i] (one element)',
            'benefits[i].text.ar|en, words[i].word, words[i].meaning.ar|en, gradings[i].grade.ar|en, gradings[i].scholar.ar|en, references[i].book.ar|en',
            'context (title, text, narrator and isnad together; category scholarly_context or editorial)',
        ],
        'elementIdentity' => 'A list element is named by its index AND the hash of its content (originalHash). If the list was reordered the review follows the content; if the element changed or went, the review is stale. The index alone is never trusted.',
        'issueTypes' => array_map(static fn (string $t): array => ['type' => $t, 'nature' => hadithReviewNature($t)], HADITH_REVIEW_ISSUES),
        'natures' => ['defect' => 'a confirmed error', 'improvement' => 'a style suggestion, not an error', 'scholarly' => 'needs a scholar\'s judgement', 'verification' => 'needs checking against a source'],
        'languages' => HADITH_REVIEW_LANGUAGES,
        'severities' => HADITH_REVIEW_SEVERITIES,
        'itemFields' => [
            'create' => ['op', 'id (optional rv-…)', 'hadithId', 'fieldPath', 'language', 'category', 'issueType', 'severity', 'originalExcerpt (a quote that is really in the current text; empty if the field is empty)',
                'originalHash (optional: sha-256 of the current content; checked when sent)', 'suggestedText {ar,en}', 'reason {ar,en} (required in one language)',
                'references [{title,locator,url,sourceId}]', 'sourceId (a registered source)', 'sourceRevision', 'groupId', 'alignment', 'rightsStatus (pending or restricted)'],
            'update' => ['op', 'id', 'expectedReviewRevision (the review\'s current revision)', '…the fields above, replacing the stored ones; only a draft, a review that needs changes, or a stale review (re-anchored with the current originalHash) can be updated; it returns to draft'],
            'inspect' => ['op', 'hadithId', 'fieldPath (a whole field, list or context)', 'originalHash (optional)', 'note'],
        ],
        'alignment' => ['relations' => HADITH_REVIEW_RELATIONS, 'targets' => '[{path: benefits[i] or words[i], hash, language: ar|en}]; the first target is the review\'s own fieldPath',
            'rules' => ['one-to-one: one Arabic item, one English item', 'one-to-many: one Arabic, several English', 'many-to-one: several Arabic, one English', 'unmatched: one item with no counterpart'],
            'never' => 'Items are never merged, removed or filled automatically, and never matched by order alone; the review only records how they relate and what is proposed.'],
        'lifecycle' => ['statuses' => HADITH_REVIEW_STATUSES, 'transitions' => HADITH_REVIEW_TRANSITIONS,
            'mcp' => 'MCP creates reviews as draft and may update drafts; every other step (in_review, approved, needs_changes, rejected, resolved, rights) is a person in the dashboard.',
            'stale' => 'A review becomes stale when the content it is about changes; a change to another field does not make it stale. It is kept with its history. Approving or resolving needs the content to be as reviewed. Resolving needs a note on how the issue was dealt with.'],
        'rights' => ['values' => HADITH_REVIEW_RIGHTS, 'rules' => ['New reviews are pending. No create or update can send "permitted" (not even by the owner) or release a restriction.',
            'permitted is granted only by the owner\'s rights action in the dashboard, with a mandatory note on what it rests on. A restricted review cannot be approved or resolved.',
            'A permission holds only while what it rested on is unchanged: the suggested wording, the source and the sources in the references (and their licence facts), the reviewed content, the alignment. Any change returns the rights to pending, and every change of rights is in the history.',
            'References that name a sourceId must name a registered source. Reviews never change a source or its rights.',
            'The owner\'s approval to save a batch is not evidence of the right to use third-party wording, and approval of a review is not publication.']],
        'protection' => 'Imported Arabic text, translations, explanations, benefits, word meanings, grades, references and editorial notes are never changed by a review, whatever the source allows. A suggestion for wording from a source that forbids modification stays a note. Reviews are staff-only: not in the public API, the offline packages or the app.',
        'limits' => ['itemsPerBatch' => HADITH_REVIEW_MAX_BATCH, 'payloadBytes' => HADITH_REVIEW_MAX_BYTES, 'textCharacters' => HADITH_REVIEW_MAX_TEXT, 'excerptCharacters' => HADITH_REVIEW_MAX_EXCERPT,
            'listPageMax' => HADITH_REVIEW_LIST_MAX, 'responseBytes' => HADITH_REVIEW_RESPONSE_MAX, 'confirmationSeconds' => HADITH_REVIEW_TOKEN_TTL,
            'note' => 'An answer that would not fit is refused with a request to send fewer items; results are never cut.'],
        'batches' => 'In one batch a review is created or updated once: two updates of one id, a create and an update of one id, or one field inspected twice with different notes are conflicts, and a batch with any conflict or error offers no confirmation and saves nothing.',
        'workflow' => ['1. hadith_review_contract', '2. read the hadith (hadith_get_item) and copy exact excerpts', '3. hadith_preview_reviews (nothing is saved)', '4. show the owner the preview',
            '5. after the owner\'s explicit yes: hadith_commit_reviews with the same payload, the confirmation and ownerConfirmed: true',
            'The confirmation is bound to this key, this payload and what the preview decided; it expires, and a changed hadith or review makes it stale. Sending the same batch again creates nothing twice.'],
    ];
}

/** Read-only glossary suggestions shown in the authenticated editorial dashboard. */
function hadithEditorialGlossarySuggestions(PDO $db, string $id): array
{
    if (!hadithReviewTablesReady($db)) return [];
    $q = $db->prepare("SELECT id, suggested_ar, suggested_en, rights_status, status FROM hadith_reviews
        WHERE hadith_id = ? AND category = 'words' ORDER BY seq LIMIT 100");
    $q->execute([$id]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Review counts, separated from public hadith records and package metadata. */
function hadithEditorialPipelineStats(PDO $db): array
{
    hadithReviewMigrate($db);
    $result = [];
    $rows = $db->query("SELECT e.book_id, COUNT(*) AS observations, COUNT(DISTINCT r.hadith_id) AS observed,
        COUNT(DISTINCT CASE WHEN r.status IN ('approved','resolved') AND r.target_current = 1 THEN r.hadith_id END) AS reviewed
        FROM hadith_reviews r JOIN (SELECT DISTINCT book_id, stable_id FROM hadith_entry_index) e ON e.stable_id = r.hadith_id
        GROUP BY e.book_id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) $result[$row['book_id']] = $row;
    return $result;
}
