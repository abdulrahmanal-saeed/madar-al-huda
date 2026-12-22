<?php
declare(strict_types=1);
if (!defined('MADAR_ADMIN')) define('MADAR_ADMIN', true);
require __DIR__ . '/m4_http_support.php';
require __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/quran-editions.php';
require_once __DIR__ . '/quran_edition_support.php';

/*
 * M4-11 over real HTTP, only through the page: three files uploaded in pieces, built, looked at privately, added to the draft,
 * published after its preview, read as the app reads it, stopped and given back. The package is SYNTHETIC unless MADAR_QPC_V1_SRC
 * names the folder of the owner's original QPC V1 files; then the same steps run on the real edition (local trial, no rights claim).
 */
function hq(bool $ok, string $what): void { static $n = 0; if (!$ok) { fwrite(STDERR, "FAILED: $what\n"); exit(1); } $n++; if ($what === 'done') echo "quran editions over HTTP: {$n} checks passed\n"; }
$real = (string) getenv('MADAR_QPC_V1_SRC');
$site = new M4Site('mushaf');
$own = null;
if ($real === '') {
    $own = sys_get_temp_dir() . '/madar-qes-' . bin2hex(random_bytes(4));
    $files = qesFiles($own);
    register_shutdown_function(static fn () => qesRemove($own));
} else {
    $files = ['layout' => $real . '/qpc-v1-15-lines.db', 'words' => $real . '/qpc-v1-glyph-codes-wbw.json', 'fonts' => $real . '/ttf.zip'];
    foreach ($files as $f) if (!is_file($f)) { echo "NOT_RUN: {$f} is not there\n"; exit(0); }
}
$key = $real === '' ? 'trial-print' : 'qpc-v1';
$Q = 'section=quran_catalog';
$guest = static function (string $query) use ($site): array {   // a visitor with no cookie, as the app is
    $body = (string) file_get_contents($site->url($query), false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0]]));
    preg_match('/ (\d{3})/', $http_response_header[0], $m);
    return [(int) $m[1], $body, implode("\n", $http_response_header)];
};
$feedQuran = static fn (): array => (static function (array $b): array { return $b['library']['quran'] ?? []; })((array) json_decode($guest('feed=library')[1], true));

$said = static function (string $html): string { preg_match_all('/<p[^>]*class="[^"]*(?:notice|alert)[^"]*"[^>]*>(.*?)<\/p>/su', $html, $m); return trim(strip_tags(implode(' | ', $m[1]))); };

// 1. Upload in pieces, with one piece sent twice and one file that is not what it said.
$page = $site->get($Q);
hq($site->status === 200 && str_contains($page, 'إضافة مصحف من ملفاته الأصلية') && str_contains($page, 'لا ملفات مكتملة بعد'), 'the page opens with nothing uploaded');
$csrf = M4Site::csrf($page);
$upload = static function (string $kind, string $bytes, ?string $hash = null) use ($site, $Q, $csrf, $key): array {
    $start = $site->multipart($Q, ['csrf' => $csrf, 'action' => 'qr_upload_start', 'key' => $key, 'kind' => $kind, 'bytes' => strlen($bytes), 'sha256' => $hash ?? hash('sha256', $bytes)], null);
    if (!isset($start['uploadId'])) return $start;
    $step = min((int) $start['chunkBytes'], max(1, intdiv(strlen($bytes), 2)));
    for ($at = 0; $at < strlen($bytes); $at = $sent['received']) {
        $sent = $site->multipart($Q, ['csrf' => $csrf, 'action' => 'qr_upload_chunk', 'uploadId' => $start['uploadId'], 'offset' => $at], substr($bytes, $at, $step));
        if (!isset($sent['received'])) return $sent;
        if ($at === 0) $site->multipart($Q, ['csrf' => $csrf, 'action' => 'qr_upload_chunk', 'uploadId' => $start['uploadId'], 'offset' => 0], substr($bytes, 0, $step));
    }
    return $site->multipart($Q, ['csrf' => $csrf, 'action' => 'qr_upload_finish', 'uploadId' => $start['uploadId']], null);
};
$wrong = $upload('layout', (string) file_get_contents($files['layout']), str_repeat('a', 64));
hq($site->status >= 400 && !str_contains($site->get($Q), 'وصل تخطيط'), 'a file that is not the one announced is not kept: ' . json_encode($wrong, JSON_UNESCAPED_UNICODE));
foreach ($files as $kind => $path) { $done = $upload($kind, (string) file_get_contents($path)); hq($site->status === 200, "{$kind} uploaded: " . json_encode($done, JSON_UNESCAPED_UNICODE)); }
$page = $site->get($Q);
hq(str_contains($page, 'الملفات الثلاثة مكتملة'), 'the three files are complete');
$denied = $guest($Q);
hq($denied[0] !== 200 || !str_contains($denied[1], 'إضافة مصحف'), 'a visitor does not see the page');

// 2. Build and look.
$meta = $real === '' ? ['name_ar' => 'مصحف صناعي للاختبار', 'name_en' => 'Synthetic test mushaf', 'source' => 'qul', 'license' => 'Synthetic', 'attribution_ar' => 'صناعي', 'attribution_en' => 'Synthetic']
    : ['name_ar' => 'مصحف المدينة النبوية، طبعة 1405هـ', 'name_en' => 'Madinah Mushaf, 1405H print', 'source' => 'qul', 'license' => 'Layout: CC BY 4.0. Fonts and glyphs: KFGQPC Mushaf terms (text not seen)',
        'attribution_ar' => 'مجمع الملك فهد لطباعة المصحف الشريف، عبر QUL', 'attribution_en' => 'King Fahd Glorious Quran Printing Complex, via QUL'];
$page = $site->submit($Q, ['value="qr_hosted_build"'], $meta);
hq(str_contains($page, 'بُنيت نسخة 1'), 'built from the page: ' . $site->status . ' ' . $said($page));
$look = $site->get("{$Q}&mushaf={$key}&v=1&p=3");
hq(str_contains($look, 'class="mushaf-sheet"') && substr_count($look, 'class="glyphs') >= 9 && preg_match('/style="/', substr($look, (int) strpos($look, 'mushaf-preview'), 4000)) === 0, 'a chosen page is drawn in its own lines');
$css = $site->get("quran_edition_preview=css&key={$key}&version=1&page=2");
hq($site->status === 200 && str_contains($css, 'quran_edition_preview=font'), 'the preview has its page font');
$font = $site->get("quran_edition_preview=font&key={$key}&version=1&page=2");
hq(substr($font, 0, 4) === "\0\1\0\0", 'the font itself is served to the owner');
foreach (["quran_edition_preview=css&key={$key}&version=1&page=2", "quran_edition_preview=font&key={$key}&version=1&page=2"] as $private) hq($guest($private)[0] === 403, 'a visitor cannot open the private preview');
$site->get('quran_edition_preview=font&key=..%2F..%2Fx&version=1&page=1');
hq($site->status === 404, 'a path is not a key');
$site->get("quran_edition_preview=font&key={$key}&version=1&page=99999");
hq($site->status === 404, 'a page past the end is refused');
hq($guest("feed=quran-edition&key={$key}&version=1")[0] === 404 && $guest("feed=quran-edition-file&key={$key}&version=1&page=1&kind=font")[0] === 404, 'built is not published: the feeds say so');

// 3. Draft, publication preview, publish.
$site->submit("{$Q}&mushaf={$key}&v=1&p=1", ['value="qr_hosted_use"'], ['rights' => 'تجربة محلية فقط']);
hq($guest("feed=quran-edition&key={$key}&version=1")[0] === 404 && !isset($feedQuran()['hosted']), 'a draft is not published either');
$publish = static function () use ($site, $Q, $said): string {
    $page = $site->get($Q);
    $form = M4Site::form($page, 'value="qr_publish_preview"') ?? throw new RuntimeException('no publication preview form');
    $preview = $site->send($form[0] !== '' ? $form[0] : $Q, $form[1]);
    if ($site->status === 303) $preview = $site->get($site->location());
    $confirm = M4Site::form($preview, 'name="m4_token"', 'value="publish"') ?? throw new RuntimeException('no confirmation: ' . $said($preview) . ' ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) strstr($preview, '<main')))), 0, 900));
    $site->send($confirm[0] !== '' ? $confirm[0] : $Q, $confirm[1]);
    $after = $site->status === 303 ? $site->get($site->location()) : $site->last;
    if (!str_contains($after, 'نُشر') && !str_contains($after, 'تم نشر')) throw new RuntimeException("not published ({$site->status}): " . $said($after) . ' | preview: ' . $said($preview));
    return $preview;
};
$preview = $publish();
hq(str_contains($preview, $meta['name_ar']), 'the publication preview names the edition');
$row = $feedQuran()['hosted'][0] ?? [];
hq(($row['key'] ?? '') === $key && $row['available'] === true && !isset($row['rights']), 'published: the app\'s feed offers it and keeps the private note out: ' . json_encode($row, JSON_UNESCAPED_UNICODE));

// 4. Read as the app reads: the index is the one named, every file is the one in the index.
[$status, $manifest, $head] = $guest("feed=quran-edition&key={$key}&version=1");
hq($status === 200 && hash('sha256', $manifest) === $row['manifest'], 'the index is the one the feed names');
$m = json_decode($manifest, true);
hq($m['pages'] === $row['pages'] && ($real === '' || $m['pages'] === 604), 'its page count');
$look = $real === '' ? range(1, $m['pages']) : [1, 2, 3, 50, 77, 151, 302, 303, 453, 603, 604];
foreach ($look as $p) foreach (['data' => 0, 'font' => 2] as $kind => $at) {
    [$status, $bytes] = $guest("feed=quran-edition-file&key={$key}&version=1&page={$p}&kind={$kind}");
    if ($status !== 200 || hash('sha256', $bytes) !== $m['files'][$p - 1][$at]) hq(false, "page {$p} {$kind}");
}
hq(true, 'every page read has the bytes of the index');
preg_match('/^ETag: (\S+)/mi', $head, $etag);
$site->get("feed=quran-edition&key={$key}&version=1", ['If-None-Match: ' . $etag[1]]);
hq($site->status === 304, 'an unchanged index costs one 304');
foreach (['page=0&kind=data', 'page=1&kind=zip', 'page=1', 'page=99999&kind=font', 'page[]=1&kind=font'] as $bad) hq($guest("feed=quran-edition-file&key={$key}&version=1&{$bad}")[0] === 400, "refused: {$bad}");
hq($guest('feed=quran-edition&key=madinah&version=1')[0] === 404, 'the installed editions are not served from here');
$feeds = ['published' => json_decode($guest('feed=library')[1], true)];   // what the app gets at three moments, for its own test (published_quran_test.dart)
$keep = getenv('MADAR_KEEP_STORE');   // the store of this run, for the app's end-to-end test
if (is_string($keep) && $keep !== '') { if (!is_dir($keep)) mkdir($keep, 0700, true); file_put_contents("{$keep}/library.json", $guest('feed=library')[1]); }

// 5. Stop and give back, each through the preview.
$toggle = static function (string $label) use ($site, $Q, $publish): void { $site->submit($Q, ['value="qr_hosted_toggle"', $label]); $publish(); };
$toggle('إيقاف في المسودة');
$row = $feedQuran()['hosted'][0] ?? [];
hq(($row['available'] ?? null) === false && $guest("feed=quran-edition-file&key={$key}&version=1&page=1&kind=font")[0] === 404, 'stopped: known to the app, not served');
hq(str_contains($site->get($Q), 'موقوفة') && $site->get("{$Q}&mushaf={$key}&v=1&p=1") !== '' && $site->status === 200, 'the owner still has it and its preview');
$feeds['stopped'] = json_decode($guest('feed=library')[1], true);
$toggle('إتاحة في المسودة');
hq($guest("feed=quran-edition&key={$key}&version=1")[1] === $manifest, 'given back: the very same index');

// 6. The order of the audio sources, published, and back to the usual.
$first = static fn (string $k, array $on): string => $site->submit($Q, ['value="qr_audio_save"'], ['first' => $k, 'enabled[]' => $on]);
$first('mp3quran', ['mp3quran', 'quran-foundation']);
$publish();
hq(array_column($feedQuran()['audioSources'] ?? [], 'key') === ['mp3quran', 'quran-foundation'], 'the order of the audio sources reaches the feed');
$feeds['sources'] = json_decode($guest('feed=library')[1], true);
if (is_string($capture = getenv('MADAR_CAPTURE_FEEDS')) && $capture !== '') file_put_contents($capture, json_encode(array_map(static fn (array $f): array => ['version' => $f['version'], 'library' => ['quran' => $f['library']['quran']]], $feeds), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
$before = json_encode($feedQuran());
$first('mp3quran', []);
hq($site->status !== 303 && json_encode($feedQuran()) === $before, 'switching every audio source off is refused');
hq($site->complaints() === '', 'no PHP complaint: ' . $site->complaints());
hq(true, 'done');
