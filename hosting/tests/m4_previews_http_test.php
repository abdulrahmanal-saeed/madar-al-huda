<?php
declare(strict_types=1);
require __DIR__ . '/m4_http_support.php';

/*
 * M4-11 regression, over real HTTP: a publication preview asked for on the library, Quran, defaults and worship pages is SHOWN on that page
 * with its single-use confirmation (it used to be lost to a redirect), writes nothing by itself, and publishes only when confirmed.
 */
function hp(bool $ok, string $what): void { static $n = 0; if (!$ok) { fwrite(STDERR, "FAILED: $what\n"); exit(1); } $n++; if ($what === 'done') echo "M4 previews over HTTP: {$n} checks passed\n"; }
$site = new M4Site('previews');
$published = static fn (): string => hash('sha256', (string) $site->db()->query('SELECT published FROM library')->fetchColumn());
// One small draft change, so there is something to publish.
$site->submit('section=quran_catalog', ['value="qr_audio_save"'], ['first' => 'mp3quran', 'enabled[]' => ['mp3quran', 'quran-foundation']]);
$before = $published();
$last = null;
foreach (['library_catalog' => 'lib_publish_preview', 'quran_catalog' => 'qr_publish_preview', 'defaults_catalog' => 'df_publish_preview', 'worship_catalog' => 'ws_publish_preview'] as $section => $action) {
    $page = $site->get("section={$section}");
    $form = M4Site::form($page, 'value="' . $action . '"');
    hp($form !== null, "{$section} has its preview button");
    $shown = $site->send($form[0] !== '' ? $form[0] : "section={$section}", $form[1]);
    hp($site->status === 200 && str_contains($shown, 'معاينة نشر المكتبة</h2>'), "{$section}: the preview is on the page ({$site->status})");
    $confirm = M4Site::form($shown, 'name="m4_token"', 'value="publish"');
    hp($confirm !== null && $published() === $before, "{$section}: it carries a confirmation and wrote nothing");
    $last = $confirm;
}
$site->submit('section=quran_catalog', ['value="qr_edition_toggle"', 'value="madinah"']);
$site->send($last[0], $last[1]);
hp($published() === $before, 'a confirmation of an older draft publishes nothing after the draft moved on');
$shown = $site->get('section=quran_catalog');
hp(!str_contains($shown, 'name="m4_token"'), 'opening the page again shows no confirmation');
$form = M4Site::form($shown, 'value="qr_publish_preview"');
$shown = $site->send('section=quran_catalog', $form[1]);
$confirm = M4Site::form($shown, 'name="m4_token"', 'value="publish"');
$site->send($confirm[0], $confirm[1]);
hp($published() !== $before, 'the confirmation just shown publishes');
$after = $published();
$site->send($confirm[0], $confirm[1]);
hp($published() === $after, 'and only once');
hp($site->complaints() === '', 'no PHP complaint: ' . $site->complaints());
hp(true, 'done');
