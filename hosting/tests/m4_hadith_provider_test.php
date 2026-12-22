<?php
declare(strict_types=1);
require __DIR__ . '/../admin/hadith-providers.php';

/*
 * M4-04, REQ-038: the Hadith source is chosen from a fixed list of supported sources; its address, attribution and terms come from
 * that list, never from the owner; grading is never touched; and outages end in a cached, installed or honest "unavailable" answer.
 */
function mh(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $message);
}
function mhrefused(callable $work, string $contains = ''): void
{
    try {
        $work();
    } catch (InvalidArgumentException $error) {
        if ($contains !== '' && !str_contains($error->getMessage(), $contains)) throw new RuntimeException('Refused for the wrong reason: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('FAILED: expected a refusal' . ($contains !== '' ? ' containing "' . $contains . '"' : ''));
}
$NOW = 1_800_000_000;

// 1. The supported list: internal archive and external provider are different kinds, every entry has attribution and terms in both languages.
$providers = hadithProviders();
mh(array_keys($providers) === ['internal-archive', 'hadeethenc'], 'the supported list is fixed');
mh($providers['internal-archive']['kind'] === 'internal' && $providers['internal-archive']['host'] === null && $providers['internal-archive']['needsConnection'] === false, 'the internal archive needs no connection');
mh($providers['hadeethenc']['kind'] === 'external' && $providers['hadeethenc']['host'] === 'hadeethenc.com', 'the external provider has a fixed host');
foreach ($providers as $id => $p) {
    foreach (['label', 'attribution', 'terms'] as $field) mh(trim($p[$field]['ar']) !== '' && trim($p[$field]['en']) !== '', "$id has $field in both languages");
    mh(!isset($p['grading']) && !isset($p['grade']), "$id carries no grading of its own");
}

// 2. A choice is validated against the list; free addresses and made-up attribution or grading are refused.
$ok = hadithProviderValidate(['primary' => 'hadeethenc', 'secondary' => 'internal-archive', 'useCached' => true]);
mh($ok === ['primary' => 'hadeethenc', 'secondary' => 'internal-archive', 'useCached' => true], 'a valid choice is kept as is');
mh(hadithProviderValidate(['primary' => 'internal-archive'])['secondary'] === null && hadithProviderValidate(['primary' => 'internal-archive', 'secondary' => ''])['secondary'] === null, 'the secondary is optional');
foreach ([['primary' => 'https://evil.example/api'], ['primary' => 'other'], ['primary' => 'hadeethenc', 'secondary' => 'other'], ['primary' => 'hadeethenc', 'secondary' => 'hadeethenc'], [], 'hadeethenc', ['primary' => ['hadeethenc']]] as $bad) {
    mhrefused(fn () => hadithProviderValidate($bad));
}
foreach (['url' => 'https://free.example/api', 'host' => 'free.example', 'attribution' => 'mine', 'terms' => 'none', 'grade' => 'sahih', 'grading' => 'sahih', 'license' => 'cc0'] as $key => $value) {
    mhrefused(fn () => hadithProviderValidate(['primary' => 'hadeethenc', $key => $value]), 'القائمة المدعومة');
}
mhrefused(fn () => hadithProviderValidate(['primary' => 'hadeethenc', 'useCached' => 'yes']), 'النسخة المخزّنة');

// 3. The draft stores only the choice; readers get it rebuilt from the list (so a stored attribution can never be invented).
$draft = hadithProviderDraft(['library' => ['articles' => []]], ['primary' => 'hadeethenc', 'secondary' => 'internal-archive', 'useCached' => false]);
mh($draft['library']['hadithProvider'] === ['primary' => 'hadeethenc', 'secondary' => 'internal-archive', 'useCached' => false] && $draft['library']['articles'] === [], 'the draft keeps only the choice');
mh(!isset(hadithProviderDraft($draft, null)['library']['hadithProvider']), 'removing the choice returns to the app default');
$public = hadithProviderPublic($draft);
mh($public['primary'] === 'hadeethenc' && count($public['providers']) === 2 && $public['providers'][0]['host'] === 'hadeethenc.com' && $public['providers'][0]['attribution'] === $providers['hadeethenc']['attribution'], 'readers get host, attribution and terms from the list');
$tampered = $draft;
$tampered['library']['hadithProvider']['attribution'] = 'Invented credit';
mh(hadithProviderPublic($tampered) === null && !isset(hadithProviderProject($tampered)['library']['hadithProvider']), 'a tampered stored choice is dropped, not repaired');
$gone = $draft;
$gone['library']['hadithProvider']['primary'] = 'discontinued';
mh(hadithProviderPublic($gone) === null, 'a provider that is no longer supported is dropped');
mh(hadithProviderProject(['library' => []]) === ['library' => []], 'projecting a payload with no choice changes nothing');
mh(hadithProviderProject($draft)['library']['hadithProvider']['providers'][1]['id'] === 'internal-archive', 'the projection embeds what readers need');

// 4. Outages: the primary, the secondary, the cache, the installed archive, and the honest "unavailable".
$choice = ['primary' => 'hadeethenc', 'secondary' => null, 'useCached' => true];
$published = ['provider' => 'hadeethenc', 'status' => 'published', 'fetchedAt' => $NOW - 3 * 86400];
$r = hadithProviderResolve($choice, [], [], false, $NOW);
mh($r['source'] === 'live' && $r['provider'] === 'hadeethenc' && $r['attribution'] === $providers['hadeethenc']['attribution'], 'everything up: live, with attribution');
foreach (['down', 'timeout', 'invalid'] as $failure) {
    $r = hadithProviderResolve($choice, ['hadeethenc' => $failure], [$published], false, $NOW);
    mh($r['source'] === 'cache' && $r['tried'][0]['outcome'] === $failure && $r['attribution'] !== null, "primary $failure: a valid cached published copy is shown with attribution");
}
$r = hadithProviderResolve($choice, ['hadeethenc' => 'timeout'], [], false, $NOW);
mh($r['source'] === 'none' && $r['provider'] === null && $r['attribution'] === null && str_contains($r['message'], 'غير متاح'), 'timeout with no cache and no archive: an honest unavailable answer, no text');
$r = hadithProviderResolve($choice, ['hadeethenc' => 'down'], [$published], true, $NOW);
mh($r['source'] === 'cache', 'a cached copy is preferred to the installed archive when the owner allows cache');
$r = hadithProviderResolve($choice, ['hadeethenc' => 'down'], [], true, $NOW);
mh($r['source'] === 'bundled' && $r['provider'] === 'internal-archive', 'no cache: the installed archive is the last good version');
// Never from a cache that is withdrawn, draft or expired.
foreach (['withdrawn', 'draft'] as $status) {
    $r = hadithProviderResolve($choice, ['hadeethenc' => 'down'], [['status' => $status] + $published], false, $NOW);
    mh($r['source'] === 'none', "a $status cached entry is never shown");
}
$r = hadithProviderResolve($choice, ['hadeethenc' => 'down'], [['fetchedAt' => $NOW - 400 * 86400] + $published], false, $NOW);
mh($r['source'] === 'none', 'an expired cached entry is not eligible');
$r = hadithProviderResolve(['useCached' => false] + $choice, ['hadeethenc' => 'down'], [$published], false, $NOW);
mh($r['source'] === 'none', 'when the owner turns the cache off, a cached copy is not used');
$r = hadithProviderResolve(['primary' => 'hadeethenc', 'secondary' => 'internal-archive', 'useCached' => true], ['hadeethenc' => 'timeout'], [], true, $NOW);
mh($r['source'] === 'bundled' && count($r['tried']) === 2 && $r['tried'][0]['outcome'] === 'timeout' && $r['tried'][1]['outcome'] === 'up', 'the secondary provider answers after the primary times out');
$r = hadithProviderResolve(['primary' => 'internal-archive', 'secondary' => 'hadeethenc', 'useCached' => true], [], [], false, $NOW);
mh($r['source'] === 'live' && $r['provider'] === 'hadeethenc', 'an internal primary with nothing installed falls to the external secondary');
mhrefused(fn () => hadithProviderResolve(['primary' => 'https://free.example'], [], [], false, $NOW));
// A cached copy of a different provider than the chosen ones is still its own provider's copy and shows its own attribution.
$r = hadithProviderResolve(['primary' => 'internal-archive', 'secondary' => null, 'useCached' => true], [], [], false, $NOW);
mh($r['source'] === 'none', 'no installed package and no secondary: unavailable, not a guess');

// 5. Grading is not in this module.
$source = (string) file_get_contents(__DIR__ . '/../admin/hadith-providers.php');
mh(preg_match('/function\s+\w*(grad|sahih|hukm)\w*/i', $source) === 0, 'no function here reads or changes a grading');

echo "m4 hadith provider (REQ-038): all checks passed\n";
