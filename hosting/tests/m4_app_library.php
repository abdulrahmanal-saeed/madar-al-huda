<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/m4_http_support.php';
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/governance.php';
require_once __DIR__ . '/../admin/defaults-resources.php';
require_once __DIR__ . '/../admin/quran-resources.php';

/*
 * What the owner changes on the library, Quran, defaults and worship pages, as the app receives it.
 *
 *   php m4_app_library.php <file>   writes the feeds of three publications, for the app's tests (managed_feeds_test.dart):
 *     start    nothing chosen yet            changed  every choice made on its own page, then published after its preview
 *     back     the choices taken back the same way
 *   and `pictures`: the covers and the portrait as the draft holds them. A picture is a visual change, so its publication stays closed
 *   until its layout is proven (M4-13); this run checks that it is, then takes them out and publishes the rest.
 *
 * Two series and three articles are seeded as already published; every CHANGE goes through a page. All of it is synthetic.
 */
$file = $argv[1] ?? '';
if ($file === '') { fwrite(STDERR, "usage: php m4_app_library.php <file>\n"); exit(2); }
$site = new M4Site('library');
$say = static function (bool $ok, string $what) use ($site): void { if (!$ok) { fwrite(STDERR, "FAILED: {$what} (" . $site->status . ")\n"); exit(1); } };

$media = static fn (string $c): array => ['audio' => ['file' => 'Library-' . str_repeat($c, 32) . '.mp3', 'bytes' => 2048, 'sha256' => str_repeat($c, 64)]];
$episode = static fn (string $id, int $n, string $c): array => ['id' => $id, 'number' => $n, 'title' => ['ar' => "حلقة {$n}", 'en' => "Episode {$n}"], 'media' => $media($c)];
[$one, $two, $three] = array_map(static fn (string $n): string => 'season-' . str_repeat($n, 16), ['1', '2', '3']);
$series = [
    ['id' => 's-seerah', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'السيرة', 'en' => 'Seerah'], 'items' => [], 'contentType' => 'seerah', 'seasons' => [
        ['id' => $one, 'title' => ['ar' => 'الموسم الأول', 'en' => 'Season one'], 'episodes' => [$episode('ep-a', 1, 'a'), $episode('ep-b', 2, 'b'), $episode('ep-c', 3, 'c')]],
        ['id' => $two, 'title' => ['ar' => 'الموسم الثاني', 'en' => 'Season two'], 'episodes' => [$episode('ep-d', 1, 'd')]]]],
    ['id' => 's-companions', 'kind' => 'links', 'visible' => true, 'title' => ['ar' => 'الصحابة', 'en' => 'Companions'], 'items' => [], 'contentType' => 'companions', 'seasons' => [
        ['id' => $three, 'title' => ['ar' => 'العشرة', 'en' => 'The ten'], 'episodes' => [$episode('ep-e', 1, 'e'), $episode('ep-f', 2, 'f')]]]],
];
$article = static fn (string $id): array => ['id' => $id, 'categoryId' => 'heart', 'title' => ['ar' => "عنوان {$id}", 'en' => "Title {$id}"],
    'description' => ['ar' => 'وصف عربي', 'en' => 'English description'], 'body' => ['ar' => "نص عربي {$id}", 'en' => "English body {$id}"], 'references' => ['ar' => 'مرجع', 'en' => 'Reference'],
    'lifecycle' => ['state' => 'approved']];
$db = $site->db();
$body = json_decode((string) $db->query('SELECT draft FROM library')->fetchColumn(), true);
$body['appearance']['sections'] = [...$body['appearance']['sections'], ...$series];
$body['library']['articles'] = array_map($article, ['both-stay', 'english-only', 'english-stands-in']);
$db->prepare('UPDATE library SET draft = ?, published = ?')->execute([encode($body), encode($body)]);
unset($db);

$feed = static function (string $q) use ($site): array { $out = json_decode((string) file_get_contents($site->url($q)), true); return is_array($out) ? $out : throw new RuntimeException($q); };
$capture = static fn (): array => ['library' => $feed('feed=library'), 'articles' => $feed('feed=articles&reader=2'), 'articlesOld' => $feed('feed=articles')];
$publish = static function () use ($site, $say): void {
    $page = $site->get('section=library_catalog');
    $form = M4Site::form($page, 'value="lib_publish_preview"') ?? throw new RuntimeException('no preview button');
    $shown = $site->send($form[0] !== '' ? $form[0] : 'section=library_catalog', $form[1]);
    $confirm = M4Site::form($shown, 'name="m4_token"', 'value="publish"') ?? throw new RuntimeException('no confirmation: ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) strstr($shown, '<main')))), 0, 1500));
    $site->send($confirm[0], $confirm[1]);
    $say($site->status === 303, 'published');
    $page = $site->get($site->location());
    $say(str_contains($page, 'نُشر') || str_contains($page, 'تم نشر'), 'and says so');
};
$draft = static function (string $section, array $needles, array $values) use ($site, $say): void {
    $page = $site->submit("section={$section}", $needles, $values);
    $say(!str_contains($page, 'class="alert error"') && str_contains($page, 'مسودة'), implode(' ', $needles) . ': ' . trim(strip_tags(implode(' | ', preg_match_all('/<p class="(?:alert|notice)[^>]*>(.*?)<\/p>/su', $page, $m) ? $m[1] : []))));
};
$out = ['note' => 'Written by hosting/tests/m4_app_library.php from the real feeds; synthetic content only.', 'start' => $capture()];

// Series: another order, covers and an old name, for both sections.
$draft('library_catalog', ['value="episode_down"', 'value="ep-a"'], []);
$draft('library_catalog', ['value="episode_up"', 'value="ep-f"'], []);
$draft('library_catalog', ['value="aliases"', 'value="s-seerah"'], ['aliases' => 'old-seerah']);
$draft('library_catalog', ['value="aliases"', 'value="s-companions"'], ['aliases' => 'sahaba']);
$draft('library_catalog', ['value="series_cover"', 'value="s-seerah"'], ['cover' => 'https://covers.example.test/seerah.jpg']);
$draft('library_catalog', ['value="season_cover"', 'value="' . $three . '"'], ['cover' => 'https://covers.example.test/ten.jpg']);
// Articles: Arabic withdrawn, once with nothing in its place and once with English allowed to stand in.
$draft('library_catalog', ['value="lib_article_draft"', 'value="english-only"'], ['locale_ar' => null]);
$draft('library_catalog', ['value="lib_article_draft"', 'value="english-stands-in"'], ['locale_ar' => null, 'fallback_en' => '1']);
$draft('library_catalog', ['value="lib_provider_save"'], ['primary' => 'internal-archive', 'secondary' => '', 'use_cached' => null]);
// Quran: a reciter's details, the translation off, the publisher's recordings first.
$draft('quran_catalog', ['value="qr_reciter_save"', 'value="mp3quran-121"'], ['riwaya' => 'warsh', 'license' => 'verified', 'timing' => 'none', 'portrait' => 'https://www.mp3quran.net/synthetic/reciter.jpg', 'disabled' => '2, 18']);
$draft('quran_catalog', ['value="qr_translation_set"'], []);
$draft('quran_catalog', ['value="qr_audio_save"'], ['first' => 'mp3quran', 'enabled[]' => ['mp3quran', 'quran-foundation']]);
// The pictures stop the publication; they are kept for the app's test, then removed.
$raw = json_decode((string) $site->db()->query('SELECT draft FROM library')->fetchColumn(), true);
$out['pictures'] = ['appearance' => ['sections' => array_values(array_filter($raw['appearance']['sections'], static fn (array $s): bool => $s['kind'] === 'links'))], 'library' => ['quran' => quranResourcesPublic($raw)], 'reciters' => $raw['reciters'] ?? null];
$form = M4Site::form($site->get('section=library_catalog'), 'value="lib_publish_preview"');
$shown = $site->send($form[0] !== '' ? $form[0] : 'section=library_catalog', $form[1]);
$say(str_contains($shown, 'غلاف يتغيّر') && M4Site::form($shown, 'name="m4_token"', 'value="publish"') === null, 'a picture cannot be published before its layout is proven');
$draft('library_catalog', ['value="series_cover"', 'value="s-seerah"'], ['cover' => '']);
$draft('library_catalog', ['value="season_cover"', 'value="' . $three . '"'], ['cover' => '']);
$draft('quran_catalog', ['value="qr_reciter_save"', 'value="mp3quran-121"'], ['portrait' => '']);
// Defaults.
$draft('defaults_catalog', ['value="df_reading_save"'], ['font_size' => '32', 'paper' => 'warm', 'mode' => 'swipe']);
$draft('defaults_catalog', ['value="df_memorize_save"'], ['target' => '7', 'view' => 'firstWord']);
$draft('defaults_catalog', ['value="df_playback_save"'], ['speed' => '1.25']);
$draft('defaults_catalog', ['value="df_prayer_set"'], ['country' => 'EG', 'method' => 'muslimWorldLeague', 'hanafi' => '1', 'iqama_fajr' => '33']);
$draft('defaults_catalog', ['value="df_qibla_save"'], ['guidance_ar' => 'ابتعد عن المعادن', 'guidance_en' => 'Stay away from metal']);
$draft('defaults_catalog', ['value="df_calendar_save"'], ['hijri_adjust' => '1', 'hidden[]' => ['islamic-new-year']]);
$ramadan = defaultsGregorian(1450, 9, 1);
$draft('defaults_catalog', ['value="df_override_set"'], ['occasion' => 'ramadan-start', 'hijri_year' => '1450', 'gregorian' => defaultsAddDays($ramadan, 1)]);
// Worship.
$price = static fn (string $m, string $p): array => ["{$m}_currency" => 'EGP', "{$m}_price" => $p, "{$m}_source" => 'Synthetic source', "{$m}_url" => 'https://prices.example.test/', "{$m}_asof" => gmdate('Y-m-d'), "{$m}_age" => '30'];
$draft('worship_catalog', ['value="ws_zakat_save"'], ['basis' => 'silver'] + $price('gold', '5000.5') + $price('silver', '60'));
$draft('worship_catalog', ['value="ws_defaults_save"'], ['tasbih_phrase' => '2', 'tasbih_goal' => '100', 'khatma_pages' => '4']);
$publish();
$out['changed'] = $capture() + ['ramadanTabular' => $ramadan];

$draft('library_catalog', ['value="lib_provider_save"'], ['primary' => 'hadeethenc', 'secondary' => 'internal-archive', 'use_cached' => '1']);
$draft('library_catalog', ['value="aliases"', 'value="s-seerah"'], ['aliases' => '']);
$draft('library_catalog', ['value="lib_article_draft"', 'value="english-only"'], ['locale_ar' => '1']);
$draft('quran_catalog', ['value="qr_translation_set"'], []);
$draft('quran_catalog', ['value="qr_reciter_save"', 'value="mp3quran-121"'], ['riwaya' => 'hafs', 'timing' => 'inherit', 'portrait' => '', 'disabled' => '']);
$draft('defaults_catalog', ['value="df_reading_save"'], ['font_size' => '', 'paper' => '', 'mode' => '']);
$draft('defaults_catalog', ['value="df_prayer_remove"', 'value="EG"'], []);
$draft('defaults_catalog', ['value="df_qibla_save"'], ['guidance_ar' => '', 'guidance_en' => '']);
$draft('defaults_catalog', ['value="df_calendar_save"'], ['hijri_adjust' => '0', 'hidden[]' => null]);
$draft('worship_catalog', ['value="ws_zakat_save"'], ['basis' => 'gold', 'silver_currency' => '', 'silver_price' => '', 'silver_source' => '', 'silver_url' => '', 'silver_asof' => '']);
$draft('worship_catalog', ['value="ws_defaults_save"'], ['tasbih_phrase' => '', 'tasbih_goal' => '', 'khatma_pages' => '']);
$publish();
$out['back'] = $capture();
$say($site->complaints() === '', 'no PHP complaint: ' . $site->complaints());
if (!is_dir(dirname($file))) mkdir(dirname($file), 0777, true);
file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
echo 'captured three publications: ' . filesize($file) . " bytes\n";
