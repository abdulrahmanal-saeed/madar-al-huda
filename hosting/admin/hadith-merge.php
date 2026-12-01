<?php
declare(strict_types=1);

/*
 * How an import is merged into a hadith that already exists.
 *
 * An import adds to what is stored; it never blanks, drops or silently replaces documented data:
 *   - an empty incoming value or list never replaces a stored one;
 *   - a stored value is replaced only when the same source speaks again with a newer version (or a source that
 *     allows modification re-states it), or by an explicit `update` (a human's intent);
 *   - anything else that differs is a CONFLICT: the stored value is kept and the conflict is reported in the
 *     import preview. Different wording under the same stable id blocks the import (a different narration
 *     needs a different id, and narrations are never merged);
 *   - editorial notes are never touched by an import;
 *   - links to books (entries) are merged by identity (book, edition, number), see hadithMergeEntries().
 */

/** The identity of one link between a hadith and a book. Numbers are unique per book and edition. */
function hadithEntryKey(array $entry): string
{
    return (string) ($entry['bookId'] ?? '') . "\0" . (string) ($entry['edition'] ?? '') . "\0" . trim((string) ($entry['number'] ?? ''));
}

/**
 * Entries after an import. Existing entries keep their place and are updated only when an incoming entry has
 * the same identity; new identities are added after the existing ones; nothing is removed here (see
 * `removeEntries`, which needs a human). Repeating an import gives identical content.
 *
 * @param array<string, mixed> $old the latest body of the hadith
 * @param list<array<string, mixed>> $incoming
 * @return array{entries: list<array<string, mixed>>, conflicts: list<string>}
 */
function hadithMergeEntries(array $old, array $incoming): array
{
    $byKey = [];
    foreach ($incoming as $entry) $byKey[hadithEntryKey($entry)] = $entry;
    $merged = [];
    $seen = [];
    $conflicts = [];
    foreach ($old['entries'] ?? [] as $entry) {
        $key = hadithEntryKey($entry);
        if (isset($byKey[$key])) {
            $new = $byKey[$key];
            // A blank incoming wording never replaces the stored collection-specific wording.
            foreach (['ar', 'en'] as $language) {
                if (trim((string) ($new['text'][$language] ?? '')) === '') $new['text'][$language] = (string) ($entry['text'][$language] ?? '');
            }
            if (($new['chapterId'] ?? null) === null) $new['chapterId'] = $entry['chapterId'] ?? null;
            if ((int) ($new['order'] ?? 0) === 0) $new['order'] = $entry['order'] ?? 0;
            $merged[] = $new;
            $seen[$key] = true;
        } else {
            $merged[] = $entry;
        }
    }
    foreach ($incoming as $entry) {
        $key = hadithEntryKey($entry);
        if (!isset($seen[$key])) {
            $merged[] = $entry;
            $seen[$key] = true;
        }
    }
    return ['entries' => $merged, 'conflicts' => $conflicts];
}

/**
 * Entries removed by an explicit request.
 *
 * @param list<array<string, mixed>> $entries
 * @param list<array<string, mixed>> $removals identities: bookId, edition, number
 * @return list<array<string, mixed>>
 */
function hadithRemoveEntries(array $entries, array $removals): array
{
    $drop = [];
    foreach ($removals as $removal) $drop[hadithEntryKey($removal)] = true;
    return array_values(array_filter($entries, static fn (array $e): bool => !isset($drop[hadithEntryKey($e)])));
}

function hadithBlank(mixed $value): bool
{
    if (is_array($value)) {
        foreach ($value as $part) if (!hadithBlank($part)) return false;
        return true;
    }
    return $value === null || trim((string) $value) === '';
}

/**
 * Merges a normalised incoming hadith into the stored one.
 *
 * @param array<string, mixed> $old normalised stored body
 * @param array<string, mixed> $new normalised incoming body
 * @param array<string, array<string, mixed>> $sources source records by id
 * @param string $operation create|update|upsert
 * @return array{record: array<string, mixed>, conflicts: list<string>, blocking: list<string>, notes: list<string>}
 */
function hadithMergeRecord(array $old, array $new, array $sources, string $operation): array
{
    $conflicts = [];
    $blocking = [];
    $notes = [];
    $explicit = $operation === 'update';
    $oldSource = $old['sources'] ?? [];
    $newSource = $new['sources'] ?? [];
    $sameText = ($oldSource['text'] ?? null) !== null && ($oldSource['text'] ?? null) === ($newSource['text'] ?? null);
    $newer = $sameText && (string) ($new['sourceVersion'] ?? '') !== '' && (string) ($new['sourceVersion'] ?? '') !== (string) ($old['sourceVersion'] ?? '');
    // Whether the same source may restate a value: its newer version, or a source that allows changes.
    $mayRestate = static function (?string $partSource) use ($sources, $oldSource, $newSource, $newer, $explicit): bool {
        if ($explicit) return true;
        if ($partSource === null) return false;
        $source = $sources[$partSource] ?? null;
        return $newer || ($source !== null && ($source['modification'] ?? 'unknown') === 'allowed');
    };
    $out = $old;

    // Scalars and bilingual fields, language by language. Blank never replaces; text differences that are not
    // allowed to be restated are conflicts.
    $fields = ['title' => null, 'text' => 'text', 'intro' => 'text', 'explanation' => 'explanation', 'takhrij' => null];
    foreach ($fields as $field => $part) {
        foreach (['ar', 'en'] as $language) {
            $a = (string) ($old[$field][$language] ?? '');
            $b = (string) ($new[$field][$language] ?? '');
            if (trim($b) === '' || $a === $b) continue;
            if (trim($a) === '') { $out[$field][$language] = $b; continue; }
            $partSource = $part === null ? ($newSource['text'] ?? null) : ($newSource[$part] ?? null);
            $same = $part === null ? $sameText : (($oldSource[$part] ?? null) === ($newSource[$part] ?? null) && ($newSource[$part] ?? null) !== null);
            if ($same && $mayRestate($partSource)) {
                $out[$field][$language] = $b;
                $notes[] = $field . '.' . $language . ' restated by the same source';
            } elseif ($field === 'text' && $language === 'ar') {
                $locked = ($sources[$oldSource['text'] ?? '']['modification'] ?? 'unknown') === 'forbidden';
                $blocking[] = ($locked ? 'the text is imported from a source that forbids modification; change it only by importing the source\'s newer version. ' : '')
                    . 'The Arabic wording differs from the stored wording of this stable id; a different narration needs its own stable id';
            } else {
                $conflicts[] = $field . '.' . $language . ': stored value kept; the import offers a different one';
            }
        }
    }
    // Narrator, isnad.
    foreach (['ar', 'en'] as $language) {
        $a = (string) ($old['narrator'][$language] ?? '');
        $b = (string) ($new['narrator'][$language] ?? '');
        if (trim($b) !== '' && $a !== $b) {
            if (trim($a) === '' || ($sameText && $mayRestate($newSource['text'] ?? null))) $out['narrator'][$language] = $b;
            else $conflicts[] = 'narrator.' . $language . ': stored value kept';
        }
    }
    if (($old['narrator']['id'] ?? null) === null && ($new['narrator']['id'] ?? null) !== null) $out['narrator']['id'] = $new['narrator']['id'];
    elseif (($new['narrator']['id'] ?? null) !== null && $old['narrator']['id'] !== $new['narrator']['id']) {
        $conflicts[] = 'narrator.id: stored value kept';
    }
    $oldIsnad = (string) ($old['isnad'] ?? '');
    $newIsnad = (string) ($new['isnad'] ?? '');
    if (trim($newIsnad) !== '' && $newIsnad !== $oldIsnad) {
        if (trim($oldIsnad) === '' || ($sameText && $mayRestate($newSource['text'] ?? null))) $out['isnad'] = $newIsnad;
        else $conflicts[] = 'isnad: stored value kept';
    }
    // Editorial notes belong to editors; an import never touches them.
    $out['editorNote'] = $old['editorNote'] ?? $new['editorNote'];

    // Which source stands behind each part: filled when missing, never swapped.
    foreach (['text', 'translation', 'explanation'] as $part) {
        $a = $oldSource[$part] ?? null;
        $b = $newSource[$part] ?? null;
        if ($b === null || $a === $b) continue;
        if ($a === null) $out['sources'][$part] = $b;
        else $conflicts[] = 'sources.' . $part . ': stored source "' . $a . '" kept; the import names "' . $b . '"';
    }
    if ((string) ($old['sourceVersion'] ?? '') === '' || $newer) $out['sourceVersion'] = (string) ($new['sourceVersion'] ?? $old['sourceVersion'] ?? '');

    // Lists: union by identity, items of the same source are restated only by a newer version.
    $lists = [
        'references' => static fn (array $r): string => hadithText($r['book'] ?? [], 'ar') . '|' . hadithText($r['book'] ?? [], 'en') . '|' . ($r['number'] ?? '') . '|' . ($r['volume'] ?? '') . '|' . ($r['page'] ?? '') . '|' . ($r['edition'] ?? ''),
        'gradings' => static fn (array $g): string => ($g['sourceId'] ?? '') . '|' . hadithText($g['scholar'] ?? [], 'ar') . '|' . hadithText($g['scholar'] ?? [], 'en'),
        'benefits' => static fn (array $b): string => ($b['sourceId'] ?? '') . '|' . hadithText($b['text'] ?? [], 'ar') . '|' . hadithText($b['text'] ?? [], 'en'),
        'words' => static fn (array $w): string => ($w['sourceId'] ?? '') . '|' . ($w['word'] ?? ''),
    ];
    foreach ($lists as $name => $key) {
        $incoming = $new[$name] ?? [];
        if ($incoming === []) continue; // never replace stored items with an empty list
        $stored = $old[$name] ?? [];
        $index = [];
        foreach ($stored as $i => $item) $index[$key($item)] = $i;
        $replaceSource = null;
        if ($newer && in_array($name, ['benefits', 'words', 'gradings'], true)) $replaceSource = $newSource['text'] ?? null;
        foreach ($incoming as $item) {
            $k = $key($item);
            if (!isset($index[$k])) {
                $protected = ($sources[$item['sourceId'] ?? '']['modification'] ?? 'unknown') === 'forbidden';
                if ($stored !== [] && $protected && !$explicit && !$newer && in_array($name, ['benefits', 'words'], true)) {
                    // Adding to what a protected source published would modify it.
                    $conflicts[] = $name . ': an extra item from protected source "' . $item['sourceId'] . '" was not added to the stored list';
                    continue;
                }
                $out[$name][] = $item;
                $index[$k] = count($out[$name]) - 1;
            } elseif ($stored[$index[$k]] !== $item) {
                if ($explicit || ($replaceSource !== null && ($item['sourceId'] ?? null) === $replaceSource)) $out[$name][$index[$k]] = $item;
                elseif ($name === 'gradings' || $name === 'words') $conflicts[] = $name . ': "' . $k . '" differs; stored item kept';
                else $out[$name][] = $item;
            }
        }
    }
    $out['topics'] = array_values(array_unique(array_merge($old['topics'] ?? [], $new['topics'] ?? [])));

    $entries = hadithMergeEntries($old, $new['entries'] ?? []);
    $out['entries'] = $entries['entries'];
    return ['record' => $out, 'conflicts' => array_values(array_unique($conflicts)), 'blocking' => array_values(array_unique($blocking)), 'notes' => $notes];
}
