<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith-storage.php';

/*
 * Editorial and linguistic reviews of hadith records (P05H-24).
 *
 * A review is an OBSERVATION about one field (or one list element) of a hadith: what is wrong, what is suggested, why, and with what
 * reference. It lives in its own tables, with its own revision and history, and never touches the hadith: creating or changing a review
 * does not raise the hadith's revision, does not change its text, translation, explanation, benefits, words, grades, references or
 * editorial note, and does not publish anything. Nothing here is applied automatically; a suggestion is never a correction until a person
 * makes it through the normal hadith editing path, which keeps its own source-rights protections.
 *
 *   - MCP may create and update DRAFT reviews (preview, then the owner's explicit confirmation); it can never approve, reject, resolve
 *     or grant rights. Those steps are people in the dashboard.
 *   - Reviews are staff-only data: they are not in the public API, the offline packages or the app.
 *   - A review is anchored to the content it was written about (a hash of that field or element). When that content changes the review
 *     becomes `stale`; a change to an unrelated field does not.
 *   - The rights status of a suggestion (pending, permitted, restricted) is its own fact; an owner's approval of a batch is not evidence
 *     of the right to use third-party wording.
 * See docs/hadith/EDITORIAL_REVIEWS.md.
 */

const HADITH_REVIEW_SCHEMA_VERSION = 1;
const HADITH_REVIEW_MIGRATION = 2;
const HADITH_REVIEW_MAX_BATCH = 200;
const HADITH_REVIEW_MAX_BYTES = 4194304;
const HADITH_REVIEW_MAX_TEXT = 8000;
const HADITH_REVIEW_MAX_EXCERPT = 500;
const HADITH_REVIEW_TOKEN_TTL = 900;
const HADITH_REVIEW_LIST_MAX = 50;
const HADITH_REVIEW_RESPONSE_MAX = 1048576;
const HADITH_REVIEW_ERRORS_PER_ITEM = 8;

const HADITH_REVIEW_CATEGORIES = ['title', 'text', 'narrator', 'explanation', 'benefits', 'words', 'takhrij', 'gradings', 'references', 'editorial', 'scholarly_context'];
const HADITH_REVIEW_ISSUES = ['missing_translation', 'incomplete_translation', 'mistranslation', 'semantic_mismatch', 'terminology', 'grammar', 'spelling',
    'diacritics', 'punctuation', 'encoding', 'alignment', 'duplicate', 'attribution', 'source_verification', 'scholarly_review_required', 'style_improvement'];
const HADITH_REVIEW_LANGUAGES = ['ar', 'en', 'both'];
const HADITH_REVIEW_SEVERITIES = ['low', 'medium', 'high', 'critical'];
const HADITH_REVIEW_STATUSES = ['draft', 'in_review', 'needs_changes', 'approved', 'rejected', 'resolved', 'stale'];
/** Statuses in which a review is still an open observation: they become stale when their target changes. */
const HADITH_REVIEW_LIVE = ['draft', 'in_review', 'needs_changes', 'approved'];
const HADITH_REVIEW_RIGHTS = ['pending', 'permitted', 'restricted'];
const HADITH_REVIEW_RELATIONS = ['one-to-one', 'one-to-many', 'many-to-one', 'unmatched'];
const HADITH_REVIEW_OPS = ['create', 'update', 'inspect'];
/**
 * The only moves between statuses a person can make from the dashboard. `stale` is entered by the system when the reviewed content
 * changes; a stale review leaves it by being re-anchored (an update against the current content) or rejected.
 */
const HADITH_REVIEW_TRANSITIONS = [
    'draft' => ['in_review', 'rejected'],
    'in_review' => ['approved', 'needs_changes', 'rejected'],
    'needs_changes' => ['in_review', 'rejected'],
    'approved' => ['resolved', 'needs_changes', 'rejected'],
    'rejected' => ['draft'],
    'resolved' => [],
    'stale' => ['rejected'],
];
/** Who may take a step: sending for review is an editor's; the decisions are the reviewer's and the owner's. */
const HADITH_REVIEW_STEP_ROLES = ['in_review' => HADITH_ROLES_EDIT, 'approved' => HADITH_ROLES_REVIEW, 'needs_changes' => HADITH_ROLES_REVIEW,
    'rejected' => HADITH_ROLES_REVIEW, 'resolved' => HADITH_ROLES_REVIEW, 'draft' => HADITH_ROLES_REVIEW];

/** What kind of observation an issue type is: a confirmed defect, a style suggestion, a matter for a scholar, or a check against a source. */
function hadithReviewNature(string $issueType): string
{
    return match ($issueType) {
        'style_improvement' => 'improvement',
        'scholarly_review_required' => 'scholarly',
        'source_verification' => 'verification',
        default => 'defect',
    };
}

// --- Schema ---------------------------------------------------------------------------------------------------------------

/** One writer upgrades; the others wait for the lock, find the work done and carry on. */
function hadithReviewMigrate(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    hadithMigrate($db);
    $applied = static fn (): bool => (bool) $db->query('SELECT 1 FROM hadith_migrations WHERE version = ' . HADITH_REVIEW_MIGRATION)->fetchColumn();
    if (!$applied()) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            if (!$applied()) {
                foreach ([
                    "CREATE TABLE hadith_reviews(
                        seq INTEGER PRIMARY KEY AUTOINCREMENT, id TEXT NOT NULL UNIQUE, hadith_id TEXT NOT NULL, field_path TEXT NOT NULL,
                        language TEXT NOT NULL, category TEXT NOT NULL, issue_type TEXT NOT NULL, severity TEXT NOT NULL,
                        original_excerpt TEXT NOT NULL DEFAULT '', original_hash TEXT NOT NULL,
                        suggested_ar TEXT NOT NULL DEFAULT '', suggested_en TEXT NOT NULL DEFAULT '',
                        reason_ar TEXT NOT NULL DEFAULT '', reason_en TEXT NOT NULL DEFAULT '',
                        refs TEXT NOT NULL DEFAULT '[]', source_id TEXT, source_revision INTEGER NOT NULL, review_revision INTEGER NOT NULL,
                        status TEXT NOT NULL, group_id TEXT, alignment TEXT, rights_status TEXT NOT NULL DEFAULT 'pending',
                        resolution_note TEXT NOT NULL DEFAULT '', dedupe_key TEXT NOT NULL UNIQUE,
                        rights_basis TEXT, target_current INTEGER NOT NULL DEFAULT 1, checked_revision INTEGER NOT NULL DEFAULT 0, original_copies INTEGER NOT NULL DEFAULT 1,
                        created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, created_by TEXT NOT NULL,
                        reviewed_at INTEGER, reviewed_by TEXT)",
                    'CREATE INDEX hadith_reviews_hadith ON hadith_reviews(hadith_id, seq)',
                    'CREATE INDEX hadith_reviews_status ON hadith_reviews(status, seq)',
                    'CREATE INDEX hadith_reviews_severity ON hadith_reviews(severity, status)',
                    'CREATE INDEX hadith_reviews_category ON hadith_reviews(category, issue_type)',
                    'CREATE INDEX hadith_reviews_language ON hadith_reviews(language, status)',
                    'CREATE INDEX hadith_reviews_group ON hadith_reviews(group_id) WHERE group_id IS NOT NULL',
                    'CREATE INDEX hadith_reviews_rights ON hadith_reviews(rights_status, status)',
                    'CREATE INDEX hadith_reviews_updated ON hadith_reviews(updated_at)',
                    'CREATE INDEX hadith_reviews_approval ON hadith_reviews(status, target_current, hadith_id)',
                    "CREATE TABLE hadith_review_history(
                        id INTEGER PRIMARY KEY AUTOINCREMENT, review_id TEXT NOT NULL, review_revision INTEGER NOT NULL, event TEXT NOT NULL,
                        actor TEXT NOT NULL, at INTEGER NOT NULL, from_status TEXT, to_status TEXT, before TEXT, after TEXT, note TEXT NOT NULL DEFAULT '')",
                    'CREATE INDEX hadith_review_history_review ON hadith_review_history(review_id, id)',
                    "CREATE TRIGGER hadith_review_history_no_update BEFORE UPDATE ON hadith_review_history
                        BEGIN SELECT RAISE(ABORT, 'review history is immutable'); END",
                    "CREATE TRIGGER hadith_review_history_no_delete BEFORE DELETE ON hadith_review_history
                        BEGIN SELECT RAISE(ABORT, 'review history is immutable'); END",
                    // One row per (field, content it was looked at): a later look at changed content adds a row, the earlier one is kept for the record.
                    "CREATE TABLE hadith_review_inspections(
                        hadith_id TEXT NOT NULL, field_path TEXT NOT NULL, content_hash TEXT NOT NULL, hadith_revision INTEGER NOT NULL,
                        checked_by TEXT NOT NULL, checked_at INTEGER NOT NULL, note TEXT NOT NULL DEFAULT '', current INTEGER NOT NULL DEFAULT 1,
                        PRIMARY KEY(hadith_id, field_path, content_hash))",
                    'CREATE INDEX hadith_review_inspections_current ON hadith_review_inspections(current, hadith_id)',
                ] as $statement) {
                    $db->exec($statement);
                }
                $db->prepare('INSERT INTO hadith_migrations(version, applied_at) VALUES (?, ?)')->execute([HADITH_REVIEW_MIGRATION, time()]);
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->exec('ROLLBACK');
            throw $error;
        }
    }
    $done[$db] = true;
    hadithReviewTablesReady($db, true);
}

/** Whether the review tables exist on this connection (they are made on first use of the review system). */
function hadithReviewTablesReady(PDO $db, bool $madeNow = false): bool
{
    static $known = null;
    $known ??= new WeakMap();
    if ($madeNow) return $known[$db] = true;
    if (isset($known[$db])) return $known[$db];
    return $known[$db] = (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'hadith_reviews'")->fetchColumn();
}

// --- Targets: what a review is about -------------------------------------------------------------------------------------

/**
 * A field path from the allowlist, parsed. Nothing else is accepted: no free-form traversal, no unknown property, no index beyond
 * a list's size (checked when it is resolved against a hadith).
 *
 * @return array{type: string, root: string, category: ?string, lang: ?string, sub: ?string, index: ?int, leaf: ?string}|null
 */
function hadithReviewParsePath(string $path): ?array
{
    $categories = ['title' => 'title', 'text' => 'text', 'explanation' => 'explanation', 'takhrij' => 'takhrij', 'editorNote' => 'editorial'];
    if (preg_match('/^(title|text|explanation|takhrij|editorNote)\.(ar|en)$/D', $path, $m) === 1) {
        return ['type' => 'scalar', 'root' => $m[1], 'category' => $categories[$m[1]], 'lang' => $m[2], 'sub' => null, 'index' => null, 'leaf' => null];
    }
    if (preg_match('/^narrator\.(ar|en|id)$/D', $path, $m) === 1) {
        return ['type' => 'scalar', 'root' => 'narrator', 'category' => 'narrator', 'lang' => $m[1] === 'id' ? null : $m[1], 'sub' => $m[1], 'index' => null, 'leaf' => null];
    }
    if ($path === 'isnad') return ['type' => 'scalar', 'root' => 'isnad', 'category' => 'narrator', 'lang' => null, 'sub' => null, 'index' => null, 'leaf' => null];
    if ($path === 'context') return ['type' => 'context', 'root' => 'context', 'category' => null, 'lang' => null, 'sub' => null, 'index' => null, 'leaf' => null];
    if (preg_match('/^(benefits|words|gradings|references)$/D', $path, $m) === 1) {
        return ['type' => 'list', 'root' => $m[1], 'category' => $m[1], 'lang' => null, 'sub' => null, 'index' => null, 'leaf' => null];
    }
    if (preg_match('/^(benefits|words|gradings|references)\[(\d{1,3})\](?:\.([a-z]+)(?:\.(ar|en))?)?$/D', $path, $m) === 1) {
        $leaf = $m[3] ?? null;
        $lang = $m[4] ?? null;
        $allowed = ['benefits' => ['text' => true], 'words' => ['word' => false, 'meaning' => true], 'gradings' => ['grade' => true, 'scholar' => true],
            'references' => ['book' => true]][$m[1]];
        if ($leaf !== null && (!array_key_exists($leaf, $allowed) || $allowed[$leaf] !== ($lang !== null))) return null;
        return ['type' => 'element', 'root' => $m[1], 'category' => $m[1], 'lang' => $lang, 'sub' => $leaf, 'index' => (int) $m[2], 'leaf' => $leaf];
    }
    return null;
}

/** Every string inside a value, for finding an excerpt in a list or an element. */
function hadithReviewLeaves(mixed $value): array
{
    if (is_string($value)) return [$value];
    if (!is_array($value)) return [];
    $out = [];
    foreach ($value as $part) foreach (hadithReviewLeaves($part) as $leaf) $out[] = $leaf;
    return $out;
}

/**
 * What a path points to in a hadith, and the fingerprint of it. A list element is found by its index AND its content hash: if the
 * list was reordered the element is found where it moved; if it changed or went, the target is gone (stale), never "whatever is now
 * at that index".
 *
 * Identity is never assumed when it has become unclear: a review of an element that was unique when it was written (`$expectedCopies` = 1)
 * is no longer confirmed once an identical element appears, even though the original is still at its index; a review written when
 * identical twins already existed keeps pointing at its own index and does not guess between them, but a further copy is new doubt.
 *
 * @param string|null $expectedHash the fingerprint the review was written against, or null to just read the current one
 * @param int|null $expectedCopies how many elements had that content when the review was written (null: not checked, as when writing one)
 * @return array{ok: bool, error: ?string, path: string, parsed: ?array, value: mixed, hash: ?string, moved: bool, copies: int}
 */
function hadithReviewResolve(array $body, string $path, ?string $expectedHash, ?int $expectedCopies = null): array
{
    $fail = static fn (string $error, ?array $parsed = null, ?string $hash = null): array => ['ok' => false, 'error' => $error, 'path' => $path, 'parsed' => $parsed,
        'value' => null, 'hash' => $hash, 'moved' => false, 'copies' => 0];
    $parsed = hadithReviewParsePath($path);
    if ($parsed === null) return $fail('fieldPath "' . mb_substr($path, 0, 60) . '" is not an allowed path');
    $value = null;
    $hash = null;
    $moved = false;
    $copies = 1;
    switch ($parsed['type']) {
        case 'scalar':
            $raw = $parsed['root'] === 'isnad' ? ($body['isnad'] ?? '')
                : ($parsed['root'] === 'narrator' ? ($body['narrator'][$parsed['sub']] ?? '') : ($body[$parsed['root']][$parsed['lang']] ?? ''));
            $value = is_string($raw) ? $raw : '';
            $hash = hadithHash($value);
            break;
        case 'context':
            $value = ['title' => $body['title'] ?? [], 'text' => $body['text'] ?? [], 'narrator' => $body['narrator'] ?? [], 'isnad' => $body['isnad'] ?? ''];
            $hash = hadithHash($value);
            break;
        case 'list':
            $value = $body[$parsed['root']] ?? [];
            $hash = hadithHash($value);
            break;
        case 'element':
            $items = $body[$parsed['root']] ?? [];
            $index = (int) $parsed['index'];
            $hashes = array_map('hadithHash', $items);
            if ($expectedHash === null) {
                if (!isset($items[$index])) return $fail('there is no element ' . $path);
            } elseif (!isset($items[$index]) || $hashes[$index] !== $expectedHash) {
                $found = [];
                foreach ($hashes as $j => $h) if ($h === $expectedHash) $found[] = $j;
                if (count($found) !== 1) {
                    return $fail($found === [] ? 'the reviewed element changed or was removed' : 'the reviewed element matches several identical elements; point at one by a changed hash',
                        $parsed, isset($items[$index]) ? $hashes[$index] : null);
                }
                $index = $found[0];
                $moved = true;
                $path = $parsed['root'] . '[' . $index . ']' . ($parsed['leaf'] !== null ? '.' . $parsed['leaf'] . ($parsed['lang'] !== null ? '.' . $parsed['lang'] : '') : '');
                $parsed['index'] = $index;
            }
            $element = $items[$index];
            $hash = $hashes[$index];
            $copies = count(array_keys($hashes, $hash, true));
            // Found where it was, but no longer the only one of its kind: the review cannot say which of them it was about.
            if ($expectedCopies !== null && !$moved && $copies > $expectedCopies) {
                return $fail('an identical element has appeared, so the reviewed one can no longer be told apart; compare the review again', $parsed, $hash);
            }
            $value = $parsed['leaf'] === null ? $element : ($parsed['lang'] !== null ? ($element[$parsed['leaf']][$parsed['lang']] ?? '') : ($element[$parsed['leaf']] ?? ''));
            break;
    }
    if ($expectedHash !== null && $parsed['type'] !== 'element' && $hash !== $expectedHash) {
        return ['ok' => false, 'error' => 'the reviewed content changed since the review was written', 'path' => $path, 'parsed' => $parsed, 'value' => $value,
            'hash' => $hash, 'moved' => false, 'copies' => 1];
    }
    return ['ok' => true, 'error' => null, 'path' => $path, 'parsed' => $parsed, 'value' => $value, 'hash' => $hash, 'moved' => $moved, 'copies' => $copies ?? 1];
}

// --- Validation and normalisation of one review ----------------------------------------------------------------------------

function hadithReviewTextError(mixed $value, string $path, int $max, bool $required = false): ?string
{
    if ($value === null || $value === '') return $required ? $path . ': required' : null;
    if (!is_string($value)) return $path . ': text';
    if (mb_strlen($value) > $max) return $path . ': at most ' . $max . ' characters';
    if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) return $path . ': control characters or invalid UTF-8';
    return null;
}

/** @return array{ar: string, en: string} */
function hadithReviewPair(mixed $value): array
{
    return ['ar' => is_array($value) && is_string($value['ar'] ?? null) ? $value['ar'] : '', 'en' => is_array($value) && is_string($value['en'] ?? null) ? $value['en'] : ''];
}

/** The stable, comparable form of a review's authorable content (what an update compares, hashes and records in history). */
function hadithReviewAuthored(array $row): array
{
    return ['hadithId' => $row['hadith_id'], 'fieldPath' => $row['field_path'], 'language' => $row['language'], 'category' => $row['category'],
        'issueType' => $row['issue_type'], 'severity' => $row['severity'], 'originalExcerpt' => $row['original_excerpt'], 'originalHash' => $row['original_hash'],
        'suggestedText' => ['ar' => $row['suggested_ar'], 'en' => $row['suggested_en']], 'reason' => ['ar' => $row['reason_ar'], 'en' => $row['reason_en']],
        'references' => json_decode((string) $row['refs'], true) ?: [], 'sourceId' => $row['source_id'], 'sourceRevision' => (int) $row['source_revision'],
        'groupId' => $row['group_id'], 'alignment' => $row['alignment'] === null ? null : json_decode((string) $row['alignment'], true),
        'rightsStatus' => $row['rights_status'], 'originalCopies' => (int) ($row['original_copies'] ?? 1)];
}

/**
 * What a "permitted" rights decision rests on: the suggested wording, the source named for it and the sources named in its references (with
 * the licence facts they carry), the content it is about and the alignment. If any of these changes, the decision no longer describes this
 * review and the rights go back to pending (see hadithReviewRightsRevalidate).
 *
 * @param array<string, array<string, mixed>> $sources registered sources by id
 */
function hadithReviewRightsBasis(array $authored, array $sources): string
{
    $ids = array_values(array_filter(array_unique(array_merge([$authored['sourceId'] ?? null], array_column($authored['references'] ?? [], 'sourceId')))));
    sort($ids);
    $facts = [];
    foreach ($ids as $id) {
        $facts[$id] = isset($sources[$id]) ? [$sources[$id]['redistribution'] ?? '', $sources[$id]['modification'] ?? '', $sources[$id]['license'] ?? '', $sources[$id]['version'] ?? ''] : null;
    }
    $targets = array_map(static fn (array $t): string => (string) $t['hash'], $authored['alignment']['targets'] ?? []);
    sort($targets);
    return hadithHash([$authored['hadithId'], $authored['fieldPath'], $authored['originalHash'], $targets, $authored['suggestedText'], $authored['sourceId'] ?? null, $authored['references'] ?? [], $facts]);
}

function hadithReviewDedupeKey(array $r): string
{
    $hashes = [$r['originalHash']];
    foreach ($r['alignment']['targets'] ?? [] as $target) $hashes[] = (string) $target['hash'];
    sort($hashes);
    return hadithHash([$r['hadithId'], $r['fieldPath'], $r['language'], $r['issueType'], $hashes, $r['suggestedText']]);
}

function hadithReviewIdFor(string $dedupeKey): string
{
    return 'rv-' . substr($dedupeKey, 0, 20);
}

function hadithReviewFieldKeys(): array
{
    return ['op', 'id', 'expectedReviewRevision', 'hadithId', 'fieldPath', 'language', 'category', 'issueType', 'severity', 'originalExcerpt', 'originalHash',
        'suggestedText', 'reason', 'references', 'sourceId', 'sourceRevision', 'groupId', 'alignment', 'rightsStatus', 'note'];
}

/**
 * Validates one create/update item against the CURRENT hadith and returns the review as it would be stored.
 *
 * @param array<string, array<string, mixed>> $sources registered sources by id
 * @return array{errors: list<string>, warnings: list<string>, record: ?array, resolved: ?array, body: ?array, item: ?array}
 */
function hadithReviewNormalize(PDO $db, array $item, array $sources, string $channel, ?array $existing): array
{
    $errors = [];
    $warnings = [];
    // By reference: the answer must carry the errors and warnings found AFTER this closure was made.
    $out = static function (?array $record = null, ?array $resolved = null, ?array $body = null, ?array $hadith = null) use (&$errors, &$warnings): array {
        return ['errors' => array_slice($errors, 0, 64), 'warnings' => $warnings, 'record' => $record, 'resolved' => $resolved, 'body' => $body, 'item' => $hadith];
    };
    if (array_diff(array_keys($item), hadithReviewFieldKeys()) !== []) {
        return array_replace($out(), ['errors' => ['unknown field(s): ' . implode(', ', array_slice(array_diff(array_keys($item), hadithReviewFieldKeys()), 0, 5))]]);
    }
    $hadithId = $item['hadithId'] ?? ($existing['hadith_id'] ?? null);
    if (!hadithStableId($hadithId)) $errors[] = 'hadithId: a stable id such as hadeethenc:4 or mh:nawawi-1';
    $hadith = $errors === [] ? hadithItem($db, 'hadith', (string) $hadithId) : null;
    if ($errors === [] && $hadith === null) $errors[] = 'hadithId: hadith "' . $hadithId . '" does not exist';
    if ($existing !== null && ($item['hadithId'] ?? $existing['hadith_id']) !== $existing['hadith_id']) $errors[] = 'hadithId: a review cannot be moved to another hadith';
    $path = $item['fieldPath'] ?? ($existing['field_path'] ?? null);
    if (!is_string($path) || $path === '') $errors[] = 'fieldPath: required';
    $parsed = is_string($path) ? hadithReviewParsePath($path) : null;
    if (is_string($path) && $path !== '' && $parsed === null) $errors[] = 'fieldPath: "' . mb_substr($path, 0, 60) . '" is not an allowed path (see hadith_review_contract)';
    $pick = static fn (string $key, string $column, mixed $default = null): mixed => array_key_exists($key, $item) ? $item[$key] : ($existing[$column] ?? $default);
    $category = $pick('category', 'category');
    $language = $pick('language', 'language');
    $issue = $pick('issueType', 'issue_type');
    $severity = $pick('severity', 'severity');
    if (!in_array($category, HADITH_REVIEW_CATEGORIES, true)) $errors[] = 'category: one of ' . implode(', ', HADITH_REVIEW_CATEGORIES);
    if (!in_array($language, HADITH_REVIEW_LANGUAGES, true)) $errors[] = 'language: ar, en or both';
    if (!in_array($issue, HADITH_REVIEW_ISSUES, true)) $errors[] = 'issueType: one of ' . implode(', ', HADITH_REVIEW_ISSUES);
    if (!in_array($severity, HADITH_REVIEW_SEVERITIES, true)) $errors[] = 'severity: low, medium, high or critical';
    if ($parsed !== null) {
        $fits = $parsed['category'] === null ? in_array($category, ['scholarly_context', 'editorial'], true) : $category === $parsed['category'];
        if (is_string($category) && in_array($category, HADITH_REVIEW_CATEGORIES, true) && !$fits) {
            $errors[] = 'category: "' . $category . '" does not match fieldPath "' . $path . '"' . ($parsed['category'] !== null ? ' (its category is ' . $parsed['category'] . ')' : '');
        }
        if ($parsed['lang'] !== null && $language !== $parsed['lang']) $errors[] = 'language: fieldPath "' . $path . '" is ' . $parsed['lang'] . ' only';
    }
    $excerpt = array_key_exists('originalExcerpt', $item) ? $item['originalExcerpt'] : ($existing['original_excerpt'] ?? '');
    $error = hadithReviewTextError($excerpt, 'originalExcerpt', HADITH_REVIEW_MAX_EXCERPT);
    if ($error !== null) $errors[] = $error;
    $excerpt = is_string($excerpt) ? $excerpt : '';
    $suggested = array_key_exists('suggestedText', $item) ? $item['suggestedText'] : hadithReviewPair(['ar' => $existing['suggested_ar'] ?? '', 'en' => $existing['suggested_en'] ?? '']);
    $reason = array_key_exists('reason', $item) ? $item['reason'] : hadithReviewPair(['ar' => $existing['reason_ar'] ?? '', 'en' => $existing['reason_en'] ?? '']);
    foreach (['suggestedText' => $suggested, 'reason' => $reason] as $name => $pair) {
        if (!is_array($pair) || array_is_list($pair) && $pair !== [] || array_diff(array_keys($pair), ['ar', 'en']) !== []) {
            $errors[] = $name . ': expected {ar, en}';
            continue;
        }
        foreach (['ar', 'en'] as $l) {
            $error = hadithReviewTextError($pair[$l] ?? '', $name . '.' . $l, HADITH_REVIEW_MAX_TEXT);
            if ($error !== null) $errors[] = $error;
        }
    }
    $suggested = hadithReviewPair($suggested);
    $reason = hadithReviewPair($reason);
    if (trim($reason['ar']) === '' && trim($reason['en']) === '') $errors[] = 'reason: say why, in Arabic or English';
    foreach (['ar', 'en'] as $l) {
        if (preg_match('/[\x{E000}-\x{F8FF}]/u', $suggested[$l]) === 1) $warnings[] = 'suggestedText.' . $l . ' contains a private-use character; check it is intended';
    }
    // References: where the suggestion comes from.
    $refs = array_key_exists('references', $item) ? $item['references'] : (json_decode((string) ($existing['refs'] ?? '[]'), true) ?: []);
    $cleanRefs = [];
    if (!is_array($refs) || !array_is_list($refs) || count($refs) > 10) {
        $errors[] = 'references: a list of at most 10';
    } else {
        foreach ($refs as $i => $ref) {
            $where = 'references[' . $i . ']';
            if (!is_array($ref) || array_diff(array_keys($ref), ['title', 'locator', 'url', 'sourceId']) !== []) { $errors[] = $where . ': {title, locator, url, sourceId}'; continue; }
            foreach (['title' => 300, 'locator' => 200, 'url' => 2048] as $k => $max) {
                $error = hadithReviewTextError($ref[$k] ?? '', $where . '.' . $k, $max);
                if ($error !== null) $errors[] = $error;
            }
            if (($ref['url'] ?? '') !== '' && !hadithHttpsUrl($ref['url'])) $errors[] = $where . '.url: https required';
            if (($ref['sourceId'] ?? null) !== null) {
                if (!hadithId($ref['sourceId'])) $errors[] = $where . '.sourceId: invalid id';
                elseif (!isset($sources[$ref['sourceId']])) $errors[] = $where . '.sourceId: source "' . $ref['sourceId'] . '" is not registered';
            }
            if (trim((string) ($ref['title'] ?? '')) === '' && trim((string) ($ref['url'] ?? '')) === '') $errors[] = $where . ': needs a title or a url';
            $cleanRefs[] = ['title' => (string) ($ref['title'] ?? ''), 'locator' => (string) ($ref['locator'] ?? ''), 'url' => (string) ($ref['url'] ?? ''),
                'sourceId' => $ref['sourceId'] ?? null];
        }
    }
    $sourceId = array_key_exists('sourceId', $item) ? $item['sourceId'] : ($existing['source_id'] ?? null);
    if ($sourceId !== null) {
        if (!hadithId($sourceId)) {
            $errors[] = 'sourceId: invalid id';
        } elseif (!isset($sources[$sourceId])) {
            $errors[] = 'sourceId: source "' . $sourceId . '" is not registered';
        } elseif (($sources[$sourceId]['redistribution'] ?? 'unknown') !== 'allowed') {
            $warnings[] = 'source "' . $sourceId . '" does not allow redistribution: the review stays staff-only and its rights remain pending';
        }
    }
    $groupId = array_key_exists('groupId', $item) ? $item['groupId'] : ($existing['group_id'] ?? null);
    if ($groupId !== null && !hadithId($groupId)) $errors[] = 'groupId: a lowercase id';
    // Rights are the owner's decision, made in the dashboard with a noted basis (hadithReviewSetRights). No create or update, from any channel,
    // can grant "permitted" or lift "restricted"; wording that changes returns to pending.
    $rights = array_key_exists('rightsStatus', $item) ? $item['rightsStatus'] : ($existing['rights_status'] ?? 'pending');
    $rightsExplicit = array_key_exists('rightsStatus', $item);
    if (!in_array($rights, HADITH_REVIEW_RIGHTS, true)) {
        $errors[] = 'rightsStatus: pending or restricted';
    } elseif ($rightsExplicit && $rights === 'permitted') {
        $errors[] = 'rightsStatus: "permitted" is granted only by the owner in the dashboard, with the basis noted; it cannot be sent in a review';
    } elseif ($rightsExplicit && $existing !== null && $existing['rights_status'] === 'restricted' && $rights !== 'restricted') {
        $errors[] = 'rightsStatus: a restricted review can be released only by the owner in the dashboard';
    } elseif ($rightsExplicit && $existing !== null && $existing['rights_status'] === 'permitted' && $rights === 'pending') {
        $warnings[] = 'the rights are returned to pending as asked';
    }
    if ($errors !== [] && ($hadith === null || $parsed === null)) return $out();

    $body = hadithLatestBody($db, 'hadith', (string) $hadithId) ?? [];
    $expectedHash = array_key_exists('originalHash', $item) ? $item['originalHash'] : ($existing['original_hash'] ?? null);
    if ($expectedHash !== null && (!is_string($expectedHash) || preg_match('/^[a-f0-9]{64}$/D', $expectedHash) !== 1)) {
        $errors[] = 'originalHash: a sha-256 hex digest';
        $expectedHash = null;
    }
    // How many identical elements there were when the review was written is checked unless the sender names the hash again: sending
    // originalHash is the explicit act of comparing again, and the number is then taken anew.
    $expectedCopies = $existing !== null && !array_key_exists('originalHash', $item) ? (int) ($existing['original_copies'] ?? 1) : null;
    $resolved = hadithReviewResolve($body, (string) $path, $expectedHash, $expectedCopies);
    if (!$resolved['ok']) {
        // A review written against content that has since changed is not saved as if it were current: say so, with the fingerprint to use.
        $errors[] = 'fieldPath "' . $path . '": ' . $resolved['error'] . ($resolved['hash'] !== null ? ' (current hash ' . $resolved['hash'] . ')' : '');
        return $out(null, $resolved, $body, $hadith);
    }
    if ($resolved['moved']) $warnings[] = 'the reviewed element moved to ' . $resolved['path'] . '; the review follows its content';
    $path = $resolved['path'];
    // The excerpt must really be in the content that is being reviewed.
    $value = $resolved['value'];
    if (is_string($value)) {
        if ($value !== '' && $excerpt === '' ) {
            $errors[] = 'originalExcerpt: quote the part of the current text this is about';
        } elseif ($value === '' && $excerpt !== '') {
            $errors[] = 'originalExcerpt: the field is empty, so there is nothing to quote';
        } elseif ($excerpt !== '' && !str_contains($value, $excerpt)) {
            $errors[] = 'originalExcerpt: not found, byte for byte, in the current ' . $path;
        }
    } elseif ($excerpt !== '') {
        $found = false;
        foreach (hadithReviewLeaves($value) as $leaf) if (str_contains($leaf, $excerpt)) { $found = true; break; }
        if (!$found) $errors[] = 'originalExcerpt: not found, byte for byte, in the current ' . $path;
    }
    if (is_string($value) && $suggested['ar'] === '' && $suggested['en'] === '' && !in_array($issue, ['scholarly_review_required', 'source_verification', 'duplicate', 'alignment', 'attribution'], true)) {
        $warnings[] = 'no suggestedText: this is recorded as an observation only';
    }
    if (is_string($value) && $value !== '' && ($suggested['ar'] === $value || $suggested['en'] === $value)) $warnings[] = 'suggestedText is identical to the current text';
    // Rights: the field's source decides whether its wording may be changed; a suggestion never overrides that.
    $fieldSource = ['text' => hadithFieldSources($body)['text'] ?? null, 'translation' => hadithFieldSources($body)['translation'] ?? null,
        'explanation' => hadithFieldSources($body)['explanation'] ?? null];
    $sourceKey = $parsed['root'] === 'text' && $parsed['lang'] === 'en' ? 'translation' : (in_array($parsed['root'], ['text', 'explanation'], true) ? $parsed['root'] : null);
    $targetSource = $sourceKey === null ? null : $fieldSource[$sourceKey];
    if (($suggested['ar'] !== '' || $suggested['en'] !== '') && $targetSource !== null && ($sources[$targetSource]['modification'] ?? 'unknown') !== 'allowed') {
        $warnings[] = 'the reviewed ' . $path . ' is wording from source "' . $targetSource . '" which does not allow modification: this stays a review note and is never applied to it; using the suggestion needs the rights verified';
    }
    // Alignment of items that do not line up between languages (benefits, word meanings).
    $alignment = array_key_exists('alignment', $item) ? $item['alignment'] : (($existing['alignment'] ?? null) === null ? null : json_decode((string) $existing['alignment'], true));
    $cleanAlignment = null;
    if ($alignment !== null) {
        $cleanAlignment = hadithReviewAlignment($alignment, $body, (string) $path, $resolved['hash'], $errors, $warnings, !array_key_exists('alignment', $item));
        if (!in_array($category, ['benefits', 'words'], true)) $errors[] = 'alignment: only for benefits and words';
    }
    $sourceRevision = array_key_exists('sourceRevision', $item) ? $item['sourceRevision'] : ($existing['source_revision'] ?? (int) $hadith['revision']);
    if (!is_int($sourceRevision) || $sourceRevision < 1 || $sourceRevision > (int) $hadith['revision']) {
        $errors[] = 'sourceRevision: the hadith revision reviewed (1–' . $hadith['revision'] . ')';
        $sourceRevision = (int) $hadith['revision'];
    } elseif ($sourceRevision < (int) $hadith['revision']) {
        $warnings[] = 'the hadith is now at revision ' . $hadith['revision'] . ' (reviewed at ' . $sourceRevision . '); the reviewed content itself is unchanged';
    }
    if ($errors !== []) return $out(null, $resolved, $body, $hadith);
    $recordBasisInput = null;
    $record = ['hadithId' => (string) $hadithId, 'fieldPath' => (string) $path, 'language' => (string) $language, 'category' => (string) $category, 'issueType' => (string) $issue,
        'severity' => (string) $severity, 'originalExcerpt' => $excerpt, 'originalHash' => (string) $resolved['hash'], 'suggestedText' => $suggested, 'reason' => $reason,
        'references' => $cleanRefs, 'sourceId' => $sourceId, 'sourceRevision' => $sourceRevision, 'groupId' => $groupId, 'alignment' => $cleanAlignment,
        'rightsStatus' => (string) $rights, 'originalCopies' => (int) $resolved['copies']];
    if ($resolved['copies'] > 1) $warnings[] = 'this element has ' . $resolved['copies'] . ' identical copies in the list; the review is tied to the one at ' . $path . ' and is not confirmed if another copy appears';
    // A permitted decision holds only while what it rests on is unchanged: the wording, the source and its licence facts, the references,
    // the content it is about. Anything else, even an owner's own edit, sends it back to pending; only the owner's rights action grants it again.
    if ($existing !== null && $record['rightsStatus'] !== 'pending' && ($existing['rights_basis'] !== null || $record['rightsStatus'] === 'permitted')) {
        if (($existing['rights_basis'] ?? null) !== hadithReviewRightsBasis($record, $sources)) {
            $record['rightsStatus'] = 'pending';
            $warnings[] = 'what the permission rested on changed (wording, source, references or content), so the rights return to pending until the owner confirms them again';
        }
    }
    return $out($record, $resolved, $body, $hadith);
}

/**
 * Checks and cleans the alignment of several original items with one review.
 *   one-to-one: one Arabic and one English item; one-to-many: one Arabic and several English; many-to-one: several Arabic and one English;
 *   unmatched: one item that has no counterpart. Items are named by path AND content hash, never by position alone, and nothing is
 *   merged, removed or filled: the review only records how the items relate and what is proposed.
 */
function hadithReviewAlignment(mixed $alignment, array $body, string $primaryPath, ?string $primaryHash, array &$errors, array &$warnings, bool $stored = false): ?array
{
    if (!is_array($alignment) || array_diff(array_keys($alignment), ['relation', 'targets']) !== [] || !in_array($alignment['relation'] ?? null, HADITH_REVIEW_RELATIONS, true)
        || !is_array($alignment['targets'] ?? null) || !array_is_list($alignment['targets']) || count($alignment['targets']) < 1 || count($alignment['targets']) > 20) {
        $errors[] = 'alignment: {relation: ' . implode('|', HADITH_REVIEW_RELATIONS) . ', targets: [{path, hash, language}] (1–20)}';
        return null;
    }
    $targets = [];
    $count = ['ar' => 0, 'en' => 0];
    $root = null;
    foreach ($alignment['targets'] as $i => $target) {
        $where = 'alignment.targets[' . $i . ']';
        // `copies` is kept by the system (how many identical items there were); a sender cannot supply it.
        if (!is_array($target) || array_diff(array_keys($target), $stored ? ['path', 'hash', 'language', 'copies'] : ['path', 'hash', 'language']) !== [] || !is_string($target['path'] ?? null)
            || !is_string($target['hash'] ?? null) || !in_array($target['language'] ?? null, ['ar', 'en'], true)) {
            $errors[] = $where . ': {path, hash, language: ar|en}';
            continue;
        }
        $parsed = hadithReviewParsePath($target['path']);
        if ($parsed === null || $parsed['type'] !== 'element' || $parsed['leaf'] !== null || !in_array($parsed['root'], ['benefits', 'words'], true)) {
            $errors[] = $where . '.path: a whole item such as benefits[2] or words[5]';
            continue;
        }
        if ($root !== null && $root !== $parsed['root']) $errors[] = $where . ': all targets must be in the same list';
        $root = $parsed['root'];
        $resolved = hadithReviewResolve($body, $target['path'], $target['hash'], $stored && is_int($target['copies'] ?? null) ? $target['copies'] : null);
        if (!$resolved['ok']) {
            $errors[] = $where . ': ' . $resolved['error'];
            continue;
        }
        if ($resolved['moved']) $warnings[] = $where . ' moved to ' . $resolved['path'];
        // The language the item is in: the one it actually has text in.
        $item = $resolved['value'];
        $text = $parsed['root'] === 'benefits' ? ($item['text'] ?? []) : ($item['meaning'] ?? []);
        if (trim((string) ($text[$target['language']] ?? '')) === '') $errors[] = $where . ': the item has no ' . $target['language'] . ' text';
        $count[$target['language']]++;
        $targets[] = ['path' => $resolved['path'], 'hash' => (string) $resolved['hash'], 'language' => $target['language'], 'copies' => (int) $resolved['copies']];
    }
    if ($errors !== [] || $targets === []) return null;
    if (count(array_unique(array_column($targets, 'path'))) !== count($targets)) $errors[] = 'alignment: an item is listed twice';
    $ok = match ($alignment['relation']) {
        'one-to-one' => $count['ar'] === 1 && $count['en'] === 1,
        'one-to-many' => $count['ar'] === 1 && $count['en'] >= 2,
        'many-to-one' => $count['ar'] >= 2 && $count['en'] === 1,
        default => count($targets) === 1,
    };
    if (!$ok) $errors[] = 'alignment: "' . $alignment['relation'] . '" does not fit the targets (' . $count['ar'] . ' Arabic, ' . $count['en'] . ' English)';
    if ($targets[0]['path'] !== $primaryPath || $targets[0]['hash'] !== $primaryHash) $errors[] = 'alignment: the first target must be the review\'s own fieldPath and its hash';
    return ['relation' => (string) $alignment['relation'], 'targets' => $targets];
}

// --- Rows, history ------------------------------------------------------------------------------------------------------

function hadithReviewRow(PDO $db, string $id): ?array
{
    $q = $db->prepare('SELECT * FROM hadith_reviews WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

function hadithReviewHistoryAdd(PDO $db, string $id, int $revision, string $event, string $actor, ?string $from, ?string $to, ?array $before, ?array $after, string $note = ''): void
{
    $db->prepare('INSERT INTO hadith_review_history(review_id, review_revision, event, actor, at, from_status, to_status, before, after, note) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id, $revision, $event, $actor, time(), $from, $to, $before === null ? null : hadithJson($before), $after === null ? null : hadithJson($after), mb_substr($note, 0, 1000)]);
}

function hadithReviewHistory(PDO $db, string $id, int $limit = 100): array
{
    $q = $db->prepare('SELECT * FROM hadith_review_history WHERE review_id = ? ORDER BY id DESC LIMIT ?');
    $q->bindValue(1, $id);
    $q->bindValue(2, $limit, PDO::PARAM_INT);
    $q->execute();
    return array_map(static fn (array $r): array => ['revision' => (int) $r['review_revision'], 'event' => $r['event'], 'actor' => $r['actor'], 'at' => (int) $r['at'],
        'from' => $r['from_status'], 'to' => $r['to_status'], 'before' => $r['before'] === null ? null : json_decode((string) $r['before'], true),
        'after' => $r['after'] === null ? null : json_decode((string) $r['after'], true), 'note' => $r['note']], $q->fetchAll(PDO::FETCH_ASSOC));
}

/** Writes a review's authorable content (create or update) and its history entry. */
function hadithReviewWrite(PDO $db, ?array $existing, array $record, string $actor, string $id, string $dedupe): int
{
    $now = time();
    $hadithRevision = (int) (hadithItem($db, 'hadith', $record['hadithId'])['revision'] ?? 0);
    $basis = $record['rightsStatus'] !== 'pending' ? ($existing['rights_basis'] ?? null) : null;
    $params = [$record['hadithId'], $record['fieldPath'], $record['language'], $record['category'], $record['issueType'], $record['severity'], $record['originalExcerpt'],
        $record['originalHash'], $record['suggestedText']['ar'], $record['suggestedText']['en'], $record['reason']['ar'], $record['reason']['en'],
        hadithJson($record['references']), $record['sourceId'], $record['sourceRevision'], $record['groupId'],
        $record['alignment'] === null ? null : hadithJson($record['alignment']), $record['rightsStatus'], $dedupe, (int) ($record['originalCopies'] ?? 1)];
    if ($existing === null) {
        $db->prepare("INSERT INTO hadith_reviews(hadith_id, field_path, language, category, issue_type, severity, original_excerpt, original_hash, suggested_ar, suggested_en,
            reason_ar, reason_en, refs, source_id, source_revision, group_id, alignment, rights_status, dedupe_key, original_copies, id, review_revision, status, rights_basis,
            target_current, checked_revision, created_at, updated_at, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,'draft',NULL,1,?,?,?,?)")->execute([...$params, $id, $hadithRevision, $now, $now, $actor]);
        hadithReviewHistoryAdd($db, $id, 1, 'created', $actor, null, 'draft', null, $record);
        return 1;
    }
    $revision = (int) $existing['review_revision'] + 1;
    $db->prepare("UPDATE hadith_reviews SET hadith_id=?, field_path=?, language=?, category=?, issue_type=?, severity=?, original_excerpt=?, original_hash=?, suggested_ar=?, suggested_en=?,
        reason_ar=?, reason_en=?, refs=?, source_id=?, source_revision=?, group_id=?, alignment=?, rights_status=?, dedupe_key=?, original_copies=?, review_revision=?, status='draft', updated_at=?,
        reviewed_at=NULL, reviewed_by=NULL, resolution_note='', rights_basis=?, target_current=1, checked_revision=? WHERE id=?")->execute([...$params, $revision, $now, $basis, $hadithRevision, $id]);
    hadithReviewHistoryAdd($db, $id, $revision, 'updated', $actor, (string) $existing['status'], 'draft', hadithReviewAuthored($existing), $record);
    return $revision;
}

// --- Plan and apply a batch ----------------------------------------------------------------------------------------------

function hadithReviewEnvelope(array $payload): array
{
    if (array_diff(array_keys($payload), ['schemaVersion', 'items']) !== [] || ($payload['schemaVersion'] ?? null) !== HADITH_REVIEW_SCHEMA_VERSION
        || !is_array($payload['items'] ?? null) || !array_is_list($payload['items']) || count($payload['items']) < 1 || count($payload['items']) > HADITH_REVIEW_MAX_BATCH
        || strlen(hadithJson($payload)) > HADITH_REVIEW_MAX_BYTES) {
        throw new InvalidArgumentException('Invalid review envelope (schemaVersion 1, 1–' . HADITH_REVIEW_MAX_BATCH . ' items, max 4 MiB)');
    }
    foreach ($payload['items'] as $i => $item) {
        if (!is_array($item) || array_is_list($item) && $item !== []) throw new InvalidArgumentException('items[' . $i . ']: object expected');
        if (!in_array($item['op'] ?? null, HADITH_REVIEW_OPS, true)) throw new InvalidArgumentException('items[' . $i . '].op: create, update or inspect');
    }
    return $payload['items'];
}

/**
 * What a batch would do, decided from the CURRENT content and reviews. It reads and decides; it writes nothing, so previewing changes
 * nothing, and the commit decides again inside its own write lock from the same function.
 *
 * @return array{results: list<array<string, mixed>>, writes: list<array<string, mixed>>}
 */
function hadithReviewPlan(PDO $db, array $items, string $channel): array
{
    hadithReviewMigrate($db);
    $sources = hadithSources($db);
    $results = [];
    $writes = [];
    $batchKeys = [];
    $batchIds = [];
    $batchInspect = [];
    foreach ($items as $index => $item) {
        $result = ['index' => $index, 'op' => $item['op'], 'status' => 'error', 'id' => null, 'hadithId' => is_string($item['hadithId'] ?? null) ? $item['hadithId'] : null,
            'fieldPath' => is_string($item['fieldPath'] ?? null) ? $item['fieldPath'] : null, 'reviewRevision' => null, 'targetHash' => null,
            'errors' => [], 'warnings' => []];
        try {
            if ($item['op'] === 'inspect') {
                $result = hadithReviewPlanInspect($db, $item, $result, $writes, $batchInspect);
            } else {
                $result = hadithReviewPlanOne($db, $item, $result, $writes, $sources, $channel, $batchKeys, $batchIds);
            }
        } catch (InvalidArgumentException $error) {
            $result['errors'][] = $error->getMessage();
        }
        if (count($result['errors']) > HADITH_REVIEW_ERRORS_PER_ITEM) {
            $result['errorsOmitted'] = count($result['errors']) - HADITH_REVIEW_ERRORS_PER_ITEM;
            $result['errors'] = array_slice($result['errors'], 0, HADITH_REVIEW_ERRORS_PER_ITEM);
        }
        $results[] = $result;
    }
    return ['results' => $results, 'writes' => $writes];
}

function hadithReviewPlanInspect(PDO $db, array $item, array $result, array &$writes, array &$batchInspect): array
{
    if (array_diff(array_keys($item), ['op', 'hadithId', 'fieldPath', 'originalHash', 'note']) !== []) {
        $result['errors'][] = 'inspect takes hadithId, fieldPath, originalHash and note only';
        return $result;
    }
    $hadith = hadithStableId($item['hadithId'] ?? null) ? hadithItem($db, 'hadith', (string) $item['hadithId']) : null;
    if ($hadith === null) {
        $result['errors'][] = 'hadithId: hadith does not exist';
        return $result;
    }
    $body = hadithLatestBody($db, 'hadith', (string) $item['hadithId']) ?? [];
    $path = is_string($item['fieldPath'] ?? null) ? $item['fieldPath'] : '';
    $parsed = hadithReviewParsePath($path);
    if ($parsed === null || $parsed['type'] === 'element') {
        $result['errors'][] = 'fieldPath: a whole field, list or "context" (not one list element)';
        return $result;
    }
    $resolved = hadithReviewResolve($body, $path, isset($item['originalHash']) && is_string($item['originalHash']) ? $item['originalHash'] : null);
    if (!$resolved['ok']) {
        $result['errors'][] = $resolved['error'] . ($resolved['hash'] !== null ? ' (current hash ' . $resolved['hash'] . ')' : '');
        return $result;
    }
    $note = is_string($item['note'] ?? null) ? $item['note'] : '';
    if (hadithReviewTextError($note, 'note', 500) !== null) {
        $result['errors'][] = 'note: text of at most 500 characters';
        return $result;
    }
    $result['targetHash'] = $resolved['hash'];
    $result['id'] = $item['hadithId'] . '#' . $path;
    // The same field twice in one batch: the same look is a duplicate; a different note for it is a conflict, never a silent last-one-wins.
    $batchKey = $item['hadithId'] . "\0" . $path;
    if (isset($batchInspect[$batchKey])) {
        if ($batchInspect[$batchKey] === $note) {
            $result['status'] = 'duplicate';
            $result['warnings'][] = 'the same inspection appears earlier in this batch';
        } else {
            $result['status'] = 'conflict';
            $result['errors'][] = 'this field is inspected twice in the batch with different notes';
        }
        return $result;
    }
    $batchInspect[$batchKey] = $note;
    // A look is recorded for the content it was made on; looking again at the same content is unchanged, at changed content adds a record.
    $q = $db->prepare('SELECT note, current FROM hadith_review_inspections WHERE hadith_id = ? AND field_path = ? AND content_hash = ?');
    $q->execute([$item['hadithId'], $path, $resolved['hash']]);
    $old = $q->fetch(PDO::FETCH_ASSOC);
    if ($old !== false && $old['note'] === $note && (int) $old['current'] === 1) {
        $result['status'] = 'unchanged';
        return $result;
    }
    $result['status'] = $old === false ? 'created' : 'updated';
    $writes[] = ['type' => 'inspect', 'index' => $result['index'], 'hadithId' => $item['hadithId'], 'path' => $path, 'hash' => $resolved['hash'], 'revision' => (int) $hadith['revision'], 'note' => $note];
    return $result;
}

function hadithReviewPlanOne(PDO $db, array $item, array $result, array &$writes, array $sources, string $channel, array &$batchKeys, array &$batchIds): array
{
    $isUpdate = $item['op'] === 'update';
    $existing = null;
    if ($isUpdate) {
        $id = $item['id'] ?? null;
        if (!is_string($id) || preg_match('/^rv-[a-z0-9][a-z0-9-]{2,60}$/D', $id) !== 1) { $result['errors'][] = 'id: the review id (rv-…) is required for update'; return $result; }
        if (!is_int($item['expectedReviewRevision'] ?? null) || $item['expectedReviewRevision'] < 1) { $result['errors'][] = 'expectedReviewRevision: the review\'s current revision is required for update'; return $result; }
        $result['id'] = $id;
        // Whatever an earlier item of this batch writes or reads under this id, a second item cannot also change it: both would start from the
        // same revision, and one of them would be lost.
        if (isset($batchIds[$id])) {
            $result['status'] = 'conflict';
            $result['errors'][] = 'review "' . $id . '" is already created or updated by item ' . ($batchIds[$id] + 1) . ' of this batch; send one update per review';
            return $result;
        }
        $existing = hadithReviewRow($db, $id);
        if ($existing === null) { $result['errors'][] = 'id: review "' . $id . '" does not exist'; return $result; }
        $batchIds[$id] = $result['index'];
        $result['hadithId'] = $existing['hadith_id'];
        if ((int) $existing['review_revision'] !== $item['expectedReviewRevision']) {
            $result['status'] = 'conflict';
            $result['reviewRevision'] = (int) $existing['review_revision'];
            $result['errors'][] = 'review revision conflict: "' . $id . '" is now at revision ' . $existing['review_revision'];
            return $result;
        }
        if (!in_array($existing['status'], ['draft', 'needs_changes', 'stale'], true)) {
            $result['errors'][] = 'only a draft, a review that needs changes, or a stale review can be updated here (this one is ' . $existing['status'] . '); a person reopens it in the dashboard';
            return $result;
        }
    } elseif (array_key_exists('expectedReviewRevision', $item)) {
        $result['errors'][] = 'expectedReviewRevision applies to update only';
        return $result;
    }
    $norm = hadithReviewNormalize($db, $item, $sources, $channel, $existing);
    $result['warnings'] = $norm['warnings'];
    if ($norm['resolved'] !== null) $result['targetHash'] = $norm['resolved']['hash'];
    if ($norm['errors'] !== [] || $norm['record'] === null) {
        $result['errors'] = $norm['errors'];
        // A conflict is content that changed under a review that named its hash; a path that points at nothing is a plain error.
        if ($norm['resolved'] !== null && !$norm['resolved']['ok'] && (($item['originalHash'] ?? $existing['original_hash'] ?? null) !== null)) $result['status'] = 'conflict';
        return $result;
    }
    $record = $norm['record'];
    $dedupe = hadithReviewDedupeKey($record);
    if (isset($batchKeys[$dedupe]) && !($isUpdate && $batchKeys[$dedupe] === $existing['id'])) {
        if ($isUpdate) {
            $result['status'] = 'conflict';
            $result['errors'][] = 'the updated review would be identical to "' . $batchKeys[$dedupe] . '", which this batch also writes';
            return $result;
        }
        $result['status'] = 'duplicate';
        $result['id'] = $batchKeys[$dedupe];
        $result['warnings'][] = 'the same review appears earlier in this batch';
        return $result;
    }
    $other = $db->prepare('SELECT id, status, review_revision FROM hadith_reviews WHERE dedupe_key = ?');
    $other->execute([$dedupe]);
    $same = $other->fetch(PDO::FETCH_ASSOC);
    if (!$isUpdate) {
        if ($same !== false) {
            $result['status'] = 'duplicate';
            $result['id'] = $same['id'];
            $result['reviewRevision'] = (int) $same['review_revision'];
            $result['warnings'][] = 'this review already exists (' . $same['id'] . ', ' . $same['status'] . '); nothing is created';
            return $result;
        }
        $explicitId = is_string($item['id'] ?? null);
        $id = $explicitId ? $item['id'] : hadithReviewIdFor($dedupe);
        if (preg_match('/^rv-[a-z0-9][a-z0-9-]{2,60}$/D', $id) !== 1) { $result['errors'][] = 'id: rv- followed by lowercase letters, digits and hyphens'; return $result; }
        // A derived id is taken from the content; if a review that was edited since still holds it, the next free one is used.
        for ($n = 2; !$explicitId && (isset($batchIds[$id]) || hadithReviewRow($db, $id) !== null) && $n < 50; $n++) $id = hadithReviewIdFor($dedupe) . '-' . $n;
        if (isset($batchIds[$id]) || hadithReviewRow($db, $id) !== null) {
            $result['status'] = 'conflict';
            $result['errors'][] = 'id "' . $id . '" is already used; send an update with its revision, or another id';
            return $result;
        }
        $result['id'] = $id;
        $result['status'] = 'created';
        $result['reviewRevision'] = 1;
        $batchKeys[$dedupe] = $id;
        $batchIds[$id] = $result['index'];
        $writes[] = ['type' => 'review', 'index' => $result['index'], 'existing' => null, 'record' => $record, 'id' => $id, 'dedupe' => $dedupe, 'revision' => 1, 'basis' => hadithReviewRightsBasis($record, $sources)];
        return $result;
    }
    if ($same !== false && $same['id'] !== $existing['id']) {
        $result['status'] = 'conflict';
        $result['errors'][] = 'the updated review would be identical to "' . $same['id'] . '"';
        return $result;
    }
    $before = hadithReviewAuthored($existing);
    if (hadithHash($before) === hadithHash($record) && $existing['status'] !== 'stale') {
        $result['status'] = 'unchanged';
        $result['reviewRevision'] = (int) $existing['review_revision'];
        if ($existing['status'] === 'needs_changes') $result['warnings'][] = 'content is identical; the review still needs changes';
        return $result;
    }
    $result['status'] = 'updated';
    $result['reviewRevision'] = (int) $existing['review_revision'] + 1;
    if ($existing['status'] === 'stale') $result['warnings'][] = 're-anchored to the current content; it returns to draft';
    $batchKeys[$dedupe] = $existing['id'];
    $writes[] = ['type' => 'review', 'index' => $result['index'], 'existing' => $existing, 'record' => $record, 'id' => $existing['id'], 'dedupe' => $dedupe, 'revision' => $result['reviewRevision'],
        'basis' => hadithReviewRightsBasis($record, $sources)];
    return $result;
}

function hadithReviewSummary(array $results): array
{
    $summary = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'duplicate' => 0, 'conflict' => 0, 'error' => 0];
    foreach ($results as $result) $summary[$result['status']]++;
    return $summary;
}

/** A token that is good only for this key, this operation, this exact payload and exactly what the preview decided, for a short time. */
function hadithReviewToken(string $secret, string $actor, string $payloadHash, string $resultsHash, int $expires): string
{
    $mac = hash_hmac('sha256', implode('|', ['commit_reviews', $actor, $payloadHash, $resultsHash, $expires]), 'hadith-review|' . $secret);
    return 'rt1.' . $expires . '.' . substr($payloadHash, 0, 8) . '.' . substr($resultsHash, 0, 8) . '.' . $mac;
}

/**
 * What a confirmation vouches for: every decision (status, id, revision, target hash, errors AND warnings) and every record that would be
 * written, exactly as it would be stored, with what the rights decision rests on (the licence facts of the sources named). If any of it
 * differs at commit, the preview is stale.
 */
function hadithReviewResultsHash(array $results, array $writes = []): string
{
    $decisions = array_map(static fn (array $r): array => [$r['index'], $r['op'], $r['status'], $r['id'], $r['reviewRevision'], $r['targetHash'], $r['errors'], $r['warnings']], $results);
    $records = array_map(static fn (array $w): array => $w['type'] === 'inspect'
        ? ['inspect', $w['index'], $w['hadithId'], $w['path'], $w['hash'], $w['revision'], $w['note']]
        : ['review', $w['index'], $w['id'], $w['dedupe'], $w['record'], (int) ($w['existing']['review_revision'] ?? 0), (string) ($w['existing']['status'] ?? ''),
            (string) ($w['existing']['rights_status'] ?? ''), $w['basis']], $writes);
    return hadithHash(['decisions' => $decisions, 'writes' => $records]);
}

/**
 * Preview (no confirmation: nothing is written) or commit (token and owner confirmation, one write lock, all or nothing).
 *
 * @param array{actor: string, channel: string, secret?: string, ownerConfirmed?: bool, maxResponseBytes?: int} $ctx
 */
function hadithReviewRun(PDO $db, array $payload, array $ctx, ?string $token = null): array
{
    $items = hadithReviewEnvelope($payload);
    $actor = $ctx['actor'];
    $secret = (string) ($ctx['secret'] ?? '');
    if ($secret === '') throw new InvalidArgumentException('This connection has no secret to bind a confirmation to');
    $payloadHash = hadithHash($payload);
    $limit = (int) ($ctx['maxResponseBytes'] ?? HADITH_REVIEW_RESPONSE_MAX);
    $guard = static function (array $results) use ($limit): void {
        // Twice: both the text and the structured copy of the answer are sent. Never cut a result off; ask for a smaller batch.
        if (strlen(hadithJson($results)) * 2 + 4096 > $limit) {
            throw new InvalidArgumentException('The answer for ' . count($results) . ' items would exceed the response limit; send fewer items per call');
        }
    };
    if ($token === null) {
        hadithReviewMigrate($db);
        $plan = hadithReviewPlan($db, $items, $ctx['channel']);
        $guard($plan['results']);
        $failed = array_filter($plan['results'], static fn (array $r): bool => $r['status'] === 'error' || $r['status'] === 'conflict');
        $expires = time() + HADITH_REVIEW_TOKEN_TTL;
        return ['saved' => false, 'confirmation' => $failed === [] ? hadithReviewToken($secret, $actor, $payloadHash, hadithReviewResultsHash($plan['results'], $plan['writes']), $expires) : null,
            'expiresAt' => $failed === [] ? $expires : null, 'errors' => count($failed), 'results' => $plan['results'], 'summary' => hadithReviewSummary($plan['results'])];
    }
    if (($ctx['ownerConfirmed'] ?? false) !== true) throw new InvalidArgumentException('The owner\'s explicit confirmation is required');
    if (preg_match('/^rt1\.(\d{9,11})\.([a-f0-9]{8})\.([a-f0-9]{8})\.([a-f0-9]{64})$/D', $token, $m) !== 1) throw new InvalidArgumentException('Invalid confirmation token');
    if ((int) $m[1] < time()) throw new InvalidArgumentException('The confirmation has expired; preview the batch again');
    if ($m[2] !== substr($payloadHash, 0, 8)) throw new InvalidArgumentException('The confirmation belongs to a different payload; preview exactly what is to be saved');
    hadithReviewMigrate($db);
    return hadithTx($db, function () use ($db, $items, $ctx, $token, $m, $secret, $actor, $payloadHash, $guard): array {
        // Decided again under the write lock, from the content and reviews as they are now.
        $plan = hadithReviewPlan($db, $items, $ctx['channel']);
        $guard($plan['results']);
        // The lifetime is checked again now that the lock is held: a wait for it must not carry an old confirmation through.
        if ((int) $m[1] < time()) throw new InvalidArgumentException('The confirmation has expired; preview the batch again');
        $resultsHash = hadithReviewResultsHash($plan['results'], $plan['writes']);
        if ($m[3] !== substr($resultsHash, 0, 8)) throw new InvalidArgumentException('The preview is stale: the hadith or its reviews changed since; preview again');
        if (!hash_equals(hadithReviewToken($secret, $actor, $payloadHash, $resultsHash, (int) $m[1]), $token)) throw new InvalidArgumentException('Invalid confirmation token');
        $failed = array_filter($plan['results'], static fn (array $r): bool => $r['status'] === 'error' || $r['status'] === 'conflict');
        if ($failed !== []) throw new InvalidArgumentException('The batch has errors; nothing was saved');
        $written = [];
        foreach ($plan['writes'] as $write) {
            $unit = $write['type'] === 'inspect' ? 'inspect:' . $write['hadithId'] . "\0" . $write['path'] : 'review:' . $write['id'];
            // The plan never lets one batch write the same review (or look twice at the same field); if it ever did, stop rather than lose an update.
            if (isset($written[$unit])) throw new RuntimeException('Internal error: a batch wrote the same record twice; nothing was saved');
            $written[$unit] = true;
            if ($write['type'] === 'inspect') {
                hadithReviewInspectWrite($db, $write, $actor);
                continue;
            }
            hadithReviewWrite($db, $write['existing'], $write['record'], $actor, $write['id'], $write['dedupe']);
        }
        return ['saved' => true, 'confirmation' => null, 'expiresAt' => null, 'errors' => 0, 'results' => $plan['results'], 'summary' => hadithReviewSummary($plan['results'])];
    });
}

/** Records that a field was looked at as it is now. Earlier looks at other content of the same field are kept, no longer current. */
function hadithReviewInspectWrite(PDO $db, array $write, string $actor): void
{
    $db->prepare('UPDATE hadith_review_inspections SET current = 0 WHERE hadith_id = ? AND field_path = ? AND content_hash <> ?')->execute([$write['hadithId'], $write['path'], $write['hash']]);
    $db->prepare('INSERT INTO hadith_review_inspections(hadith_id, field_path, content_hash, hadith_revision, checked_by, checked_at, note, current) VALUES (?,?,?,?,?,?,?,1)
        ON CONFLICT(hadith_id, field_path, content_hash) DO UPDATE SET hadith_revision = excluded.hadith_revision, checked_by = excluded.checked_by,
        checked_at = excluded.checked_at, note = excluded.note, current = 1')
        ->execute([$write['hadithId'], $write['path'], $write['hash'], $write['revision'], $actor, time(), $write['note']]);
}

/** One review saved from the dashboard (create or update), under the same rules and the same write lock. */
function hadithReviewSave(PDO $db, array $user, array $item): array
{
    hadithAssertHuman($user, HADITH_ROLES_EDIT);
    hadithReviewMigrate($db);
    return hadithTx($db, function () use ($db, $user, $item): array {
        $plan = hadithReviewPlan($db, [$item], 'admin');
        $result = $plan['results'][0];
        if (in_array($result['status'], ['error', 'conflict'], true)) throw new InvalidArgumentException(implode('; ', $result['errors']));
        foreach ($plan['writes'] as $write) {
            hadithReviewWrite($db, $write['existing'], $write['record'], hadithActor($user), $write['id'], $write['dedupe']);
        }
        return $result;
    });
}

// --- Lifecycle ---------------------------------------------------------------------------------------------------------------

/** Whether a review's target still holds the content it was written about. */
function hadithReviewTargetCurrent(PDO $db, array $row): array
{
    $body = hadithLatestBody($db, 'hadith', (string) $row['hadith_id']) ?? [];
    $resolved = hadithReviewResolve($body, (string) $row['field_path'], (string) $row['original_hash'], (int) ($row['original_copies'] ?? 1));
    $current = $resolved['ok'];
    $alignment = $row['alignment'] === null ? null : json_decode((string) $row['alignment'], true);
    foreach ($alignment['targets'] ?? [] as $target) {
        if (!hadithReviewResolve($body, (string) $target['path'], (string) $target['hash'], is_int($target['copies'] ?? null) ? $target['copies'] : null)['ok']) $current = false;
    }
    return ['current' => $current, 'resolved' => $resolved];
}

/**
 * A person's step on a review. Allowed moves are fixed (HADITH_REVIEW_TRANSITIONS); approving or resolving needs the target to still
 * be the content that was reviewed, and resolving needs a note on how the issue was dealt with. Rights are never granted here.
 */
function hadithReviewTransition(PDO $db, array $user, string $id, string $to, int $expectedRevision, string $note = ''): array
{
    hadithReviewMigrate($db);
    if (!in_array($to, HADITH_REVIEW_STATUSES, true) || $to === 'stale') throw new InvalidArgumentException('Unknown or system-only status');
    hadithAssertHuman($user, HADITH_REVIEW_STEP_ROLES[$to]);
    $actor = hadithActor($user);
    return hadithTx($db, function () use ($db, $id, $to, $expectedRevision, $note, $actor): array {
        $row = hadithReviewRow($db, $id) ?? throw new InvalidArgumentException('Review "' . $id . '" not found');
        if ((int) $row['review_revision'] !== $expectedRevision) throw new RuntimeException('Review revision conflict: "' . $id . '" is now at revision ' . $row['review_revision']);
        $from = (string) $row['status'];
        if (!in_array($to, HADITH_REVIEW_TRANSITIONS[$from] ?? [], true)) throw new InvalidArgumentException('A review that is ' . $from . ' cannot become ' . $to);
        // A permission that no longer matches what it rested on is withdrawn here too, before anything is decided on the strength of it.
        $row = hadithReviewRightsRevalidate($db, $row, hadithSources($db), 'system:rights-validator', 'what the permission rested on changed');
        $needsNote = in_array($to, ['rejected', 'needs_changes', 'resolved'], true);
        if ($needsNote && trim($note) === '') throw new InvalidArgumentException($to === 'resolved' ? 'Say how the issue was dealt with' : 'A note is required');
        if (mb_strlen($note) > 1000) throw new InvalidArgumentException('The note is at most 1000 characters');
        if (in_array($to, ['approved', 'resolved', 'in_review', 'draft'], true) && in_array($from, HADITH_REVIEW_LIVE, true)) {
            // Detected at approval too, not only when the hadith changed.
            if (!hadithReviewTargetCurrent($db, $row)['current']) {
                // Kept (not thrown), so that marking it stale is saved: the review is not approved, and says why.
                hadithReviewMarkStale($db, $row, 'system:stale-detector');
                return ['id' => $id, 'status' => 'stale', 'reviewRevision' => (int) $row['review_revision'] + 1, 'stale' => true,
                    'message' => 'The reviewed content changed since this review was written: it is now stale. Compare it again and update the review.'];
            }
        }
        if (in_array($to, ['approved', 'resolved'], true) && $row['rights_status'] === 'restricted') {
            throw new InvalidArgumentException('The rights to the suggested wording are restricted; it cannot be approved or resolved');
        }
        if ($from === 'rejected' && $to === 'draft' && !hadithReviewTargetCurrent($db, $row)['current']) {
            throw new InvalidArgumentException('The reviewed content changed since: write the review again against the current content');
        }
        $revision = (int) $row['review_revision'] + 1;
        $decided = in_array($to, ['approved', 'rejected', 'needs_changes', 'resolved'], true);
        $db->prepare('UPDATE hadith_reviews SET status = ?, review_revision = ?, updated_at = ?, reviewed_at = ?, reviewed_by = ?, resolution_note = ? WHERE id = ?')
            ->execute([$to, $revision, time(), $decided ? time() : null, $decided ? $actor : null, $needsNote ? $note : (string) $row['resolution_note'], $id]);
        hadithReviewHistoryAdd($db, $id, $revision, 'status', $actor, $from, $to,
            ['status' => $from, 'reviewedBy' => $row['reviewed_by'], 'resolutionNote' => $row['resolution_note']],
            ['status' => $to, 'reviewedBy' => $decided ? $actor : null, 'resolutionNote' => $needsNote ? $note : $row['resolution_note']], $note);
        return ['id' => $id, 'status' => $to, 'reviewRevision' => $revision];
    });
}

/** The owner's decision on whether the suggested wording may be used. An owner's approval of a batch is not evidence of rights: this is separate. */
function hadithReviewSetRights(PDO $db, array $user, string $id, string $rights, int $expectedRevision, string $note, array $provenance = []): array
{
    hadithReviewMigrate($db);
    hadithAssertHuman($user, ['owner']);
    if (!in_array($rights, HADITH_REVIEW_RIGHTS, true)) throw new InvalidArgumentException('rights: pending, permitted or restricted');
    if (trim($note) === '' || mb_strlen($note) > 1000) throw new InvalidArgumentException('Say on what basis (a note of at most 1000 characters)');
    $actor = hadithActor($user);
    return hadithTx($db, function () use ($db, $id, $rights, $expectedRevision, $note, $actor, $provenance): array {
        $row = hadithReviewRow($db, $id) ?? throw new InvalidArgumentException('Review "' . $id . '" not found');
        if ((int) $row['review_revision'] !== $expectedRevision) throw new RuntimeException('Review revision conflict: "' . $id . '" is now at revision ' . $row['review_revision']);
        if ($rights === 'permitted') {
            if (!in_array($row['status'], ['draft', 'in_review', 'needs_changes', 'approved', 'resolved'], true)) throw new InvalidArgumentException('Rights cannot be granted to a review that is ' . $row['status']);
            if (!hadithReviewTargetCurrent($db, $row)['current']) throw new InvalidArgumentException('The reviewed content changed: compare the review again before granting rights');
        }
        $basis = ($rights === 'permitted' || ($rights === 'restricted' && $provenance !== [])) ? hadithReviewRightsBasis(hadithReviewAuthored($row), hadithSources($db)) : null;
        if ($provenance === [] && $row['rights_status'] === $rights && ($rights !== 'permitted' || $row['rights_basis'] === $basis)) {
            return ['id' => $id, 'rightsStatus' => $rights, 'reviewRevision' => (int) $row['review_revision']];
        }
        $revision = (int) $row['review_revision'] + 1;
        $db->prepare('UPDATE hadith_reviews SET rights_status = ?, rights_basis = ?, review_revision = ?, updated_at = ? WHERE id = ?')->execute([$rights, $basis, $revision, time(), $id]);
        hadithReviewHistoryAdd($db, $id, $revision, 'rights', $actor, (string) $row['status'], (string) $row['status'], ['rightsStatus' => $row['rights_status']], ['rightsStatus' => $rights] + $provenance, $note);
        return ['id' => $id, 'rightsStatus' => $rights, 'reviewRevision' => $revision];
    });
}

/**
 * Withdraws a "permitted" decision whose basis no longer matches the review (its wording, source, references, content, or the licence facts of
 * the sources it names), recording it in the history. Returns the row as it is afterwards.
 *
 * @param array<string, array<string, mixed>> $sources registered sources by id
 */
function hadithReviewRightsRevalidate(PDO $db, array $row, array $sources, string $actor, string $why): array
{
    if ($row['rights_status'] !== 'permitted' && $row['rights_basis'] === null) return $row;
    // A permission is for the content the review was about: if that is gone (a change nothing reported), it lapses too.
    if ($row['rights_basis'] === hadithReviewRightsBasis(hadithReviewAuthored($row), $sources) && hadithReviewTargetCurrent($db, $row)['current']) return $row;
    $revision = (int) $row['review_revision'] + 1;
    $db->prepare("UPDATE hadith_reviews SET rights_status = 'pending', rights_basis = NULL, review_revision = ?, updated_at = ? WHERE id = ?")->execute([$revision, time(), $row['id']]);
    hadithReviewHistoryAdd($db, (string) $row['id'], $revision, 'rights', $actor, (string) $row['status'], (string) $row['status'], ['rightsStatus' => $row['rights_status']], ['rightsStatus' => 'pending'], $why);
    return hadithReviewRow($db, (string) $row['id']) ?? $row;
}

/** Marks one live review stale (its target changed), keeping it and its history. A permission it held is withdrawn: it was for other content. */
function hadithReviewMarkStale(PDO $db, array $row, string $actor, ?int $hadithRevision = null): void
{
    if (!in_array($row['status'], HADITH_REVIEW_LIVE, true)) return;
    $revision = (int) $row['review_revision'] + 1;
    $withdrawn = $row['rights_status'] === 'permitted' || $row['rights_basis'] !== null;
    $db->prepare("UPDATE hadith_reviews SET status = 'stale', review_revision = ?, updated_at = ?, reviewed_at = NULL, reviewed_by = NULL, target_current = 0,
        checked_revision = COALESCE(?, checked_revision), rights_status = CASE WHEN rights_status = 'permitted' OR rights_basis IS NOT NULL THEN 'pending' ELSE rights_status END,
        rights_basis = CASE WHEN rights_status = 'permitted' OR rights_basis IS NOT NULL THEN NULL ELSE rights_basis END WHERE id = ?")->execute([$revision, time(), $hadithRevision, $row['id']]);
    hadithReviewHistoryAdd($db, (string) $row['id'], $revision, 'stale', $actor, (string) $row['status'], 'stale',
        ['status' => $row['status'], 'rightsStatus' => $row['rights_status']], ['status' => 'stale', 'rightsStatus' => $withdrawn ? 'pending' : $row['rights_status']],
        'the reviewed content changed' . ($withdrawn ? '; the permission for the suggested wording is withdrawn' : ''));
}

/** Whether a review's target (and any aligned items) still hold the content it was written about, in a given body. */
function hadithReviewTargetsCurrent(array $row, array $body): bool
{
    $current = hadithReviewResolve($body, (string) $row['field_path'], (string) $row['original_hash'], (int) ($row['original_copies'] ?? 1))['ok'];
    foreach (($row['alignment'] === null ? [] : (json_decode((string) $row['alignment'], true)['targets'] ?? [])) as $target) {
        if (!hadithReviewResolve($body, (string) $target['path'], (string) $target['hash'], is_int($target['copies'] ?? null) ? $target['copies'] : null)['ok']) $current = false;
    }
    return $current;
}

/**
 * Called when a hadith is saved (inside its transaction), whatever the path:
 *   - a live review whose own target changed becomes stale; reviews about other fields are left alone;
 *   - a resolved review whose target changed is kept as it is but marked as no longer about the current content (history entry), so it is
 *     never counted as an approval of the current text;
 *   - each recorded inspection is marked current or not by the content it was made on (the records are kept either way).
 * A review is never deleted.
 */
function hadithReviewOnHadithSaved(PDO $db, string $hadithId, array $body, int $revision = 0): void
{
    if (!hadithReviewTablesReady($db)) return;
    $q = $db->prepare('SELECT * FROM hadith_reviews WHERE hadith_id = ?');
    $q->execute([$hadithId]);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $current = hadithReviewTargetsCurrent($row, $body);
        if (!$current && in_array($row['status'], HADITH_REVIEW_LIVE, true)) {
            hadithReviewMarkStale($db, $row, 'system:stale-detector', $revision);
            continue;
        }
        $historical = in_array($row['status'], ['resolved', 'rejected'], true);
        if (!$current && $historical && ((int) $row['target_current'] === 1 || $row['rights_status'] === 'permitted' || $row['rights_basis'] !== null)) {
            // One change of the record, one revision: the review is kept as it was decided, marked as no longer about the current text, and a
            // permission it held (for the content that changed) is withdrawn.
            $next = (int) $row['review_revision'] + 1;
            $withdrawn = $row['rights_status'] === 'permitted' || $row['rights_basis'] !== null;
            $db->prepare("UPDATE hadith_reviews SET target_current = 0, checked_revision = ?, review_revision = ?, updated_at = ?,
                rights_status = CASE WHEN rights_status = 'permitted' OR rights_basis IS NOT NULL THEN 'pending' ELSE rights_status END,
                rights_basis = CASE WHEN rights_status = 'permitted' OR rights_basis IS NOT NULL THEN NULL ELSE rights_basis END WHERE id = ?")->execute([$revision, $next, time(), $row['id']]);
            hadithReviewHistoryAdd($db, (string) $row['id'], $next, 'target_changed', 'system:stale-detector', (string) $row['status'], (string) $row['status'],
                ['targetCurrent' => true, 'rightsStatus' => $row['rights_status']], ['targetCurrent' => false, 'rightsStatus' => $withdrawn ? 'pending' : $row['rights_status']],
                'the content this review was about changed after it was decided; it no longer counts for the current text' . ($withdrawn ? '; the permission for the suggested wording is withdrawn' : ''));
        } elseif ((int) $row['target_current'] !== ($current ? 1 : 0) || (int) $row['checked_revision'] !== $revision) {
            $db->prepare('UPDATE hadith_reviews SET target_current = ?, checked_revision = ? WHERE id = ?')->execute([$current ? 1 : 0, $revision, $row['id']]);
        }
    }
    $i = $db->prepare('SELECT field_path, content_hash, current, hadith_revision FROM hadith_review_inspections WHERE hadith_id = ?');
    $i->execute([$hadithId]);
    foreach ($i->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $resolved = hadithReviewResolve($body, (string) $row['field_path'], null);
        $current = $resolved['ok'] && $resolved['hash'] === $row['content_hash'];
        if ((int) $row['current'] !== ($current ? 1 : 0) || (int) $row['hadith_revision'] !== $revision) {
            $db->prepare('UPDATE hadith_review_inspections SET current = ?, hadith_revision = ? WHERE hadith_id = ? AND field_path = ? AND content_hash = ?')
                ->execute([$current ? 1 : 0, $revision, $hadithId, $row['field_path'], $row['content_hash']]);
        }
    }
}

/** Called when a source record is saved: permissions that rested on its licence facts are withdrawn if those facts changed. */
function hadithReviewOnSourceSaved(PDO $db, string $sourceId): void
{
    if (!hadithReviewTablesReady($db)) return;
    $q = $db->prepare("SELECT * FROM hadith_reviews WHERE (rights_status = 'permitted' OR rights_basis IS NOT NULL) AND (source_id = ? OR refs LIKE ?)");
    $q->execute([$sourceId, '%"sourceId":"' . $sourceId . '"%']);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) return;
    $sources = hadithSources($db);
    foreach ($rows as $row) hadithReviewRightsRevalidate($db, $row, $sources, 'system:rights-validator', 'the licence facts of source "' . $sourceId . '" changed');
}

require_once __DIR__ . '/hadith-review-query.php';

/** New or changed high-priority scholarly issues invalidate a readiness decision. */
function hadithEditorialBlockers(PDO $db, string $id): array
{
    if (!hadithReviewTablesReady($db)) return [];
    $query = $db->prepare("SELECT id, review_revision, severity, issue_type, field_path, status FROM hadith_reviews
        WHERE hadith_id = ? AND severity IN ('high', 'critical') AND issue_type <> 'style_improvement'
          AND status IN ('draft', 'in_review', 'needs_changes', 'approved', 'stale') ORDER BY id");
    $query->execute([$id]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function hadithEditorialReadinessHash(array $blockers): string
{
    return hadithHash($blockers);
}

function hadithEditorialReady(PDO $db, string $id, int $revision, array $blockers): bool
{
    if ($blockers === []) return true;
    $query = $db->prepare("SELECT note FROM hadith_events WHERE kind = 'hadith' AND item_id = ? AND revision = ?
        AND event = 'publication_ready' ORDER BY id DESC LIMIT 1");
    $query->execute([$id, $revision]);
    return str_starts_with((string) $query->fetchColumn(), hadithEditorialReadinessHash($blockers) . ' ');
}

function hadithEditorialRecordReadiness(PDO $db, array $user, string $id, int $revision, string $expectedIssues, string $note): void
{
    hadithAssertHuman($user, HADITH_ROLES_REVIEW);
    if (trim($note) === '' || mb_strlen($note) > 900) throw new InvalidArgumentException('A scholarly readiness rationale is required (maximum 900 characters)');
    hadithTx($db, static function () use ($db, $user, $id, $revision, $expectedIssues, $note): void {
        $item = hadithItem($db, 'hadith', $id);
        if ($item === null || (int) $item['revision'] !== $revision) throw new RuntimeException('Hadith revision changed; reload the record');
        $blockers = hadithEditorialBlockers($db, $id);
        if ($blockers === [] || !hash_equals(hadithEditorialReadinessHash($blockers), $expectedIssues)) throw new RuntimeException('Editorial issues changed; reload and review them again');
        hadithEvent($db, 'hadith', $id, $revision, 'publication_ready', hadithActor($user), $expectedIssues . ' ' . trim($note));
    });
}
