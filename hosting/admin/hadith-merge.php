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
 *   - what source stands behind a value is kept true: a value from another source is added only to a part (text,
 *     translation, explanation) that has no content yet, which is then attributed to the new source; it is never
 *     mixed into content that another source wrote;
 *   - a source version counts as NEWER only when it can be shown to be (comparable and larger); merely being
 *     different proves nothing, and an older version is never applied;
 *   - editorial notes: only an explicit `update` may fill an EMPTY one (per language); a stored note is never replaced or deleted, and a
 *     general `upsert` never writes one; whatever is not applied is reported;
 *   - links to books (entries) are merged by identity (book, edition, number), see hadithMergeEntries().
 */

/**
 * How two source version labels compare: 'newer', 'older', 'same' or 'unknown'. Only numbers (1.8.0, 2026-12-01) are
 * compared, label by label; a label that cannot be compared, or numbers that disagree about which is larger, is
 * 'unknown'. A different label alone is never evidence of a newer version.
 */
function hadithVersionOrder(string $old, string $new): string
{
    $old = trim($old);
    $new = trim($new);
    if ($old === $new) return 'same';
    // A label that records WHEN data was downloaded (a snapshot, a fetch, an extraction) says nothing about which edition is newer.
    if (preg_match('/snapshot|download|fetched|retrieved|extracted|crawl/i', $old . ' ' . $new)) return 'unknown';
    $tokens = static function (string $v): array {
        preg_match_all('/\d{4}-\d{2}-\d{2}|\d+(?:\.\d+)*/', $v, $m);
        return $m[0];
    };
    $a = $tokens($old);
    $b = $tokens($new);
    if ($a === [] || count($a) !== count($b)) return 'unknown';
    $ups = $downs = 0;
    foreach ($a as $i => $x) {
        $y = $b[$i];
        $order = str_contains($x, '-') || str_contains($y, '-') ? strcmp($x, $y) : version_compare($x, $y);
        if ($order < 0) $ups++;
        elseif ($order > 0) $downs++;
    }
    if ($ups > 0 && $downs === 0) return 'newer';
    if ($downs > 0 && $ups === 0) return 'older';
    return $ups === 0 && $downs === 0 ? 'same' : 'unknown';
}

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
function hadithMergeEntries(array $old, array $incoming, bool $explicit = false): array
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
            // The wording of one appearance in one edition belongs to that edition: a blank incoming wording never replaces it,
            // and a different one is kept out (shown as a conflict) unless a person asks for the change with `update`.
            foreach (['ar', 'en'] as $language) {
                $stored = (string) ($entry['text'][$language] ?? '');
                $given = (string) ($new['text'][$language] ?? '');
                if (trim($given) === '') {
                    $new['text'][$language] = $stored;
                } elseif (trim($stored) !== '' && $stored !== $given && !$explicit) {
                    $new['text'][$language] = $stored;
                    $conflicts[] = 'entries ' . (string) ($entry['number'] ?? '') . ' (' . (string) ($entry['bookId'] ?? '') . '): the stored ' . $language . ' wording of this edition was kept; the import offers a different one';
                }
            }
            // Where the appearance sits (chapter, order) may be corrected by a new import: that is structure, and the preview shows it.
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
 * @return array{record: array<string, mixed>, conflicts: list<string>, blocking: list<string>, notes: list<string>, ignored: list<string>}
 */
function hadithMergeRecord(array $old, array $new, array $sources, string $operation): array
{
    $conflicts = [];
    $blocking = [];
    $notes = [];
    $ignored = [];
    $explicit = $operation === 'update';
    $oldSource = $old['sources'] ?? [];
    $newSource = $new['sources'] ?? [];
    $sameText = ($oldSource['text'] ?? null) !== null && ($oldSource['text'] ?? null) === ($newSource['text'] ?? null);
    $order = (string) ($new['sourceVersion'] ?? '') === '' ? 'unknown' : hadithVersionOrder((string) ($old['sourceVersion'] ?? ''), (string) $new['sourceVersion']);
    $newer = $sameText && $order === 'newer';
    if ($sameText && $order === 'older') $notes[] = 'the import carries an older source version (' . (string) $new['sourceVersion'] . ' < ' . (string) ($old['sourceVersion'] ?? '') . '); its differences are not applied';
    elseif ($sameText && $order === 'unknown' && (string) ($new['sourceVersion'] ?? '') !== '' && (string) ($new['sourceVersion'] ?? '') !== (string) ($old['sourceVersion'] ?? '')) {
        $notes[] = 'the source version label differs (' . (string) ($old['sourceVersion'] ?? '') . ' → ' . (string) $new['sourceVersion'] . ') but is not provably newer, so it does not replace stored wording';
    }
    // Parts that were empty before this import and are filled by it: their attribution moves to the incoming source.
    $filledPart = [];
    $partEmpty = static function (array $record, string $part): bool {
        $fields = ['text' => [['text', 'ar']], 'translation' => [['text', 'en']], 'explanation' => [['explanation', 'ar'], ['explanation', 'en']]][$part] ?? [];
        foreach ($fields as [$f, $l]) if (trim((string) ($record[$f][$l] ?? '')) !== '') return false;
        return true;
    };
    // Whether a value may be restated. The version label belongs to the TEXT source only, so:
    //  - an older version of the text source never replaces anything of its own by an import, not even when the source allows changes
    //    (only an explicit `update`, which a person sends against the revision they have just seen, may);
    //  - a newer text version may restate only what the text source itself wrote, never a part written by another source (a translation
    //    or explanation from elsewhere), whose version is not known here;
    //  - a part from another source is restated only by that same source when it allows modification, or by an explicit update.
    $mayRestate = static function (?string $partSource, bool $protectedField = true) use ($sources, $newSource, $newer, $explicit, $sameText, $order): bool {
        if ($partSource === null) return false;
        $isText = $partSource === ($newSource['text'] ?? null);
        $older = $isText && $sameText && $order === 'older';
        $source = $sources[$partSource] ?? null;
        $locked = $source === null || ($source['modification'] ?? 'unknown') !== 'allowed';
        // Wording a source forbids modifying is never restated from an older version, even by a person's explicit update; fields the storage does
        // not protect (title, takhrij) may be.
        if ($explicit) return !($older && $protectedField && $locked);
        if ($older) return false;
        return ($isText && $newer) || ($source !== null && ($source['modification'] ?? 'unknown') === 'allowed');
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
            // The English of `text` is the translation: it has its own source.
            $attributed = $field === 'text' && $language === 'en' ? 'translation' : $part;
            if (trim($a) === '') {
                if ($attributed === null) { $out[$field][$language] = $b; continue; }
                $storedSource = $oldSource[$attributed] ?? null;
                $givenSource = $newSource[$attributed] ?? null;
                if ($storedSource === null || $storedSource === $givenSource) {
                    $out[$field][$language] = $b;
                } elseif ($partEmpty($old, $attributed) && $givenSource !== null) {
                    $out[$field][$language] = $b;          // nothing of that part was written yet: it now belongs to the new source
                    $filledPart[$attributed] = true;
                } else {
                    $conflicts[] = $field . '.' . $language . ': not added; this ' . $attributed . ' is attributed to source "' . $storedSource . '" and the import offers a value from '
                        . ($givenSource === null ? 'an unnamed source' : 'source "' . $givenSource . '"') . ' (the two are never mixed under one attribution)';
                }
                continue;
            }
            // The source of THIS value: the translation for text.en, the explanation for explanation.*, the text source otherwise.
            $sourcePart = $attributed ?? 'text';
            $partSource = $newSource[$sourcePart] ?? null;
            $same = ($oldSource[$sourcePart] ?? null) !== null && ($oldSource[$sourcePart] ?? null) === $partSource;
            if ($same && $mayRestate($partSource, in_array($field, ['text', 'intro', 'explanation'], true))) {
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
    // Editorial notes belong to editors. An explicit `update` (a person's intent, previewed and approved like any batch) may FILL an empty
    // note, per language; nothing else ever writes one: a general `upsert` never does, and a stored note is never replaced or deleted. What
    // is not applied is reported (warning and `ignored`), never passed off as "unchanged".
    foreach (['ar', 'en'] as $language) {
        $stored = (string) ($old['editorNote'][$language] ?? '');
        $given = (string) ($new['editorNote'][$language] ?? '');
        $out['editorNote'][$language] = $stored;
        if (trim($given) === '' || $given === $stored) continue;
        $name = 'editorNote.' . $language;
        if (trim($stored) !== '') {
            $conflicts[] = $name . ': the stored editorial note was kept; an import never replaces or deletes a note (edit it in the dashboard)';
            $ignored[] = $name;
        } elseif ($explicit) {
            $out['editorNote'][$language] = $given;
            $notes[] = $name . ': empty note filled by this update';
        } else {
            $notes[] = $name . ': ignored; a general import (upsert) never writes editorial notes. Send an explicit "update" with expectedRevision to fill an empty note';
            $ignored[] = $name;
        }
    }

    // Which source stands behind each part: filled when missing, never swapped.
    foreach (['text', 'translation', 'explanation'] as $part) {
        $a = $oldSource[$part] ?? null;
        $b = $newSource[$part] ?? null;
        if ($b === null || $a === $b) continue;
        if ($a === null || isset($filledPart[$part])) $out['sources'][$part] = $b;
        elseif (!$partEmpty($old, $part) || $partEmpty($out, $part)) {
            // Nothing of this part is stored or added: the label is free to follow the new source only if the part was empty.
            if ($partEmpty($old, $part) && $partEmpty($out, $part)) $out['sources'][$part] = $b;
            else $conflicts[] = 'sources.' . $part . ': stored source "' . $a . '" kept; the import names "' . $b . '"';
        } else $conflicts[] = 'sources.' . $part . ': stored source "' . $a . '" kept; the import names "' . $b . '"';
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
                $olderBlock = !$explicit && $sameText && $order === 'older' && ($item['sourceId'] ?? null) === ($newSource['text'] ?? null);
                if ($olderBlock) $conflicts[] = $name . ': "' . $k . '" differs but comes from an older version of the same source; stored item kept';
                elseif ($explicit || ($replaceSource !== null && ($item['sourceId'] ?? null) === $replaceSource)) $out[$name][$index[$k]] = $item;
                elseif ($name === 'gradings' || $name === 'words') $conflicts[] = $name . ': "' . $k . '" differs; stored item kept';
                else $out[$name][] = $item;
            }
        }
    }
    $out['topics'] = array_values(array_unique(array_merge($old['topics'] ?? [], $new['topics'] ?? [])));

    $entries = hadithMergeEntries($old, $new['entries'] ?? [], $explicit);
    foreach ($entries['conflicts'] as $c) $conflicts[] = $c;
    $out['entries'] = $entries['entries'];
    return ['record' => $out, 'conflicts' => array_values(array_unique($conflicts)), 'blocking' => array_values(array_unique($blocking)), 'notes' => $notes, 'ignored' => $ignored];
}
