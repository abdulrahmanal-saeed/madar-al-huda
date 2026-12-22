<?php
declare(strict_types=1);

require_once __DIR__ . '/m4-preview.php';
require_once __DIR__ . '/quran-resources.php';

/*
 * M4-05: the draft writes and the preview facts of the Quran resources. The Quran settings are published with the library, so the
 * confirmation is the library's (library-m4.php, area «quran»). Saving here only ever changes the private draft.
 */

/** Runs one change on the library draft in one transaction. The draft revision the owner saw must still be current. */
function quranM4Draft(PDO $db, int $revision, callable $mutate): void
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $row = $db->query('SELECT draft, revision FROM library WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (int) $row['revision'] !== $revision) throw new InvalidArgumentException('تغيّرت المسودة. أعِد فتح الصفحة ثم احفظ التعديل.');
        $next = $mutate(json_decode((string) $row['draft'], true, 64, JSON_THROW_ON_ERROR));
        $db->prepare('UPDATE library SET draft = ?, revision = revision + 1 WHERE id = 1')->execute([encode($next)]);
        $db->exec('COMMIT');
    } catch (Throwable $failure) {
        $db->exec('ROLLBACK');
        throw $failure;
    }
}

/** The portraits readers would see, by reciter id (only for enabled reciters with valid details). */
function quranM4Portraits(?array $payload): array
{
    if ($payload === null) return [];
    $enabled = [];
    foreach ($payload['reciters'] ?? [] as $row) if (!empty($row['enabled'])) $enabled[(string) ($row['id'] ?? '')] = true;
    $out = [];
    foreach ((quranResourcesPublic($payload)['reciters'] ?? []) as $details) {
        if (isset($details['portrait']) && isset($enabled[$details['id']])) $out[$details['id']] = $details['portrait'];
    }
    ksort($out);
    return $out;
}

/** Reciters switched on, by id, with their display name. */
function quranM4Enabled(?array $payload): array
{
    $out = [];
    foreach ($payload['reciters'] ?? defaultReaders() as $row) if (!empty($row['enabled'])) $out[(string) $row['id']] = (string) ($row['ar'] ?? $row['id']);
    return $out;
}

/**
 * What the Quran part of a publication changes, in terms an owner and a reviewer can read — with sample readers (a new one and one
 * who already chose) so the effect on people is visible, not just the data. A SIMULATION on sample state; no device, no network.
 */
function quranM4Changes(array $draft, ?array $published): array
{
    $was = $published ?? [];
    $catalog = quranReaderCatalog();
    $editionsBefore = array_column(quranEditionsFor($was, 2), 'key');
    $editionsAfter = array_column(quranEditionsFor($draft, 2), 'key');
    $samples = [];
    $people = ['new reader' => null, 'chose tajweed' => 'tajweed', 'chose madinah' => 'madinah'];
    foreach (array_merge(quranStoreOf($was)['hosted'], quranStoreOf($draft)['hosted']) as $row) $people['chose ' . $row['key']] = $row['key'];
    foreach ($people as $label => $saved) {
        $samples[$label] = ['before' => quranEditionResolve($was, $saved, 2), 'after' => quranEditionResolve($draft, $saved, 2)];
    }
    $recitersBefore = quranM4Enabled($published);
    $recitersAfter = quranM4Enabled($draft);
    $detailsBefore = array_column(quranStoreOf($was)['reciterDetails'], null, 'id');
    $detailsAfter = array_column(quranStoreOf($draft)['reciterDetails'], null, 'id');
    $detailChanges = [];
    foreach (array_unique(array_merge(array_keys($detailsBefore), array_keys($detailsAfter))) as $id) {
        if (m4PreviewCanonical($detailsBefore[$id] ?? null) === m4PreviewCanonical($detailsAfter[$id] ?? null)) continue;
        $source = $catalog[$id] ?? null;
        $detailChanges[] = ['id' => (string) $id, 'name' => $recitersAfter[$id] ?? $recitersBefore[$id] ?? (string) $id,
            'before' => $detailsBefore[$id] ?? null, 'after' => $detailsAfter[$id] ?? null,
            'surahsBefore' => isset($detailsBefore[$id], $source) ? count(quranReciterEffective($detailsBefore[$id], $source)) : ($source === null ? null : count(quranCatalogSurahs($source))),
            'surahsAfter' => isset($detailsAfter[$id], $source) ? count(quranReciterEffective($detailsAfter[$id], $source)) : ($source === null ? null : count(quranCatalogSurahs($source))),
            'shippedAppHonoursSurahList' => $source !== null && isset($source['chapters'])];
    }
    $stay = array_keys(array_intersect_key($recitersBefore, $recitersAfter));
    $returning = [];
    foreach ($recitersBefore as $id => $name) $returning[] = ['id' => (string) $id, 'name' => $name, 'stillOffered' => isset($recitersAfter[$id])];
    $translations = ['before' => array_keys(array_filter(quranStoreOf($was)['translations'])), 'after' => array_keys(array_filter(quranStoreOf($draft)['translations']))];
    $needs = [];
    if (m4PreviewCanonical(quranStoreOf($was)['editions']) !== m4PreviewCanonical(quranStoreOf($draft)['editions'])) $needs[] = 'quran-edition-availability';
    $versions = static fn (array $p): array => array_map(static fn (array $h): array => ['key' => $h['key'], 'name' => $h['name']['ar'], 'version' => $h['version'], 'available' => $h['available'], 'pages' => $h['pages'], 'bytes' => $h['bytes']], quranStoreOf($p)['hosted']);
    $hosted = ['before' => $versions($was), 'after' => $versions($draft)];
    if ($hosted['before'] !== $hosted['after']) $needs[] = 'quran-new-edition';
    $audio = ['before' => quranStoreOf($was)['audioSources'], 'after' => quranStoreOf($draft)['audioSources']];
    if ($audio['before'] !== $audio['after']) $needs[] = 'quran-audio-sources';
    if ($detailChanges !== []) $needs[] = 'reciter-details';
    if ($translations['before'] !== $translations['after']) $needs[] = 'translation-catalog';
    return [
        'editions' => ['before' => $editionsBefore, 'after' => $editionsAfter, 'samples' => $samples, 'changed' => $editionsBefore !== $editionsAfter,
            'proposals' => array_column(quranStoreOf($draft)['proposals'], 'key'), 'note' => 'التطبيق الحالي لا يقرأ هذه القائمة؛ يراها الإصدار الذي يدعم بروتوكول ' . QURAN_EDITION_PROTOCOL . '. من اختار طبعة ثم أُوقفت يفتح الطبعة الأساسية، وتبقى علاماته وموضعه وملفاته.'],
        'reciters' => ['before' => $recitersBefore, 'after' => $recitersAfter, 'added' => array_values(array_diff_key($recitersAfter, $recitersBefore)),
            'removed' => array_values(array_diff_key($recitersBefore, $recitersAfter)), 'unchanged' => count($stay), 'returning' => $returning, 'details' => $detailChanges,
            'portraits' => ['before' => quranM4Portraits($published), 'after' => quranM4Portraits($draft)]],
        'hosted' => $hosted,
        'audioSources' => $audio,
        'translations' => $translations,
        'releaseNeeds' => $needs,
        'fonts' => array_map(static fn (array $f): array => ['key' => $f['key'], 'kind' => $f['kind']] + quranFontState($f), quranStoreOf($draft)['fonts']),
    ];
}
