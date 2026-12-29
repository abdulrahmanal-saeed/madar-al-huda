<?php
declare(strict_types=1);

/*
 * Selecting several library items at once (the «تحديد الكل» / multi-select buttons in the dashboard) and acting on exactly those.
 *
 *  - The browser sends `selected[]` (or `episodes[]` for recordings): plain strings, at most BULK_MAX of them, no duplicates, each short.
 *    Anything else is refused as a whole.
 *  - Each key goes through the SAME single-item code the one-by-one buttons use (so every rule, such as "built-in sections cannot be
 *    deleted" or "the item must exist", is applied to each one), and the whole selection is saved in ONE draft revision inside the existing
 *    write lock: if any item is refused, nothing at all changes.
 *  - Deleting from the draft changes nothing in the app until the draft is published, and an earlier publication can be restored from the history.
 */
const BULK_MAX = 500;
const BULK_KEY_MAX = 200;

/**
 * The submitted selection.
 *
 * @return list<string>
 */
function bulkSelection(string $name = 'selected', int $max = BULK_MAX): array
{
    $raw = $_POST[$name] ?? null;
    if ($raw === null || $raw === []) return [];
    if (!is_array($raw) || !array_is_list($raw)) throw new InvalidArgumentException('التحديد غير صالح.');
    if (count($raw) > $max) throw new InvalidArgumentException('الحد الأقصى ' . $max . ' عنصرًا في المرة الواحدة.');
    $keys = [];
    foreach ($raw as $key) {
        if (!is_string($key) || $key === '' || strlen($key) > BULK_KEY_MAX || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) throw new InvalidArgumentException('التحديد غير صالح.');
        $keys[$key] = true;
    }
    return array_map('strval', array_keys($keys));
}

/**
 * Keys that are positions in a list shift when an earlier one is removed, so they are applied from the end; ids can go in any order.
 *
 * @param list<string> $keys
 * @return list<string>
 */
function bulkOrder(array $keys): array
{
    foreach ($keys as $key) if (preg_match('/\A\d{1,9}\z/', $key) !== 1) return $keys;
    usort($keys, static fn (string $a, string $b): int => (int) $b <=> (int) $a);
    return $keys;
}

/**
 * Runs a single-item change once for each selected key, on the content as the previous one left it. [$field] is the form field the single-item
 * code reads its key from; it is restored afterwards.
 *
 * @param list<string> $keys
 * @param callable(array<string, mixed>): array<string, mixed> $one
 * @return array<string, mixed>
 */
function bulkApply(array $content, string $field, array $keys, callable $one): array
{
    $had = array_key_exists($field, $_POST);
    $before = $_POST[$field] ?? null;
    try {
        foreach (bulkOrder($keys) as $key) {
            $_POST[$field] = $key;
            $content = $one($content);
        }
    } finally {
        if ($had) $_POST[$field] = $before;
        else unset($_POST[$field]);
    }
    return $content;
}

/** Which form field the single-item DELETE of a section reads its key from, or null when the section has no per-item delete. */
function bulkDeleteField(string $section): ?string
{
    if (in_array($section, ['appearance', 'app_settings', 'season_dates', 'widget_content', 'library_promo', 'story_titles', 'adhkar_groups', 'library_sections'], true)) return null;
    return $section === 'reciters' ? 'reader' : 'original';
}

/** Which draft sections have a per-item list that can be selected (the generic content lists). */
function bulkSectionListable(string $section): bool
{
    return bulkDeleteField($section) === 'original';
}
