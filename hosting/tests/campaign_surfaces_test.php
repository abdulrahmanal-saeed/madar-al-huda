<?php
declare(strict_types=1);
require_once __DIR__ . '/hadith_support.php';
require_once __DIR__ . '/../admin/m2.php';
require_once __DIR__ . '/../admin/manage.php';

/* M5-05 (REQ-006): the two previews of the widget content page. The Android card must stay the packaged one. */
function e(string|int $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function gs(bool $ok, string $message): void { if (!$ok) throw new RuntimeException('FAILED: ' . $message); }
$root = dirname(__DIR__, 2);
$res = "$root/apps/mobile/android/app/src/main/res";
$css = (string) file_get_contents("$root/hosting/admin/widget-preview.css");
$colors = static function (string $folder) use ($res): array { preg_match_all('/name="(\w+)">(#\w+)</', (string) file_get_contents("$res/$folder/widget_colors.xml"), $m); return array_combine($m[1], $m[2]); };
$light = $colors('values');
$dark = $colors('values-night');
$rule = static function (string $selector) use ($css): string { gs(preg_match('/^' . preg_quote($selector, '/') . ' \{([^}]+)\}/m', $css, $m) === 1, "a rule for $selector"); return $m[1]; };
$same = static function (string $selector, string $argb) use ($rule): void {
    $css = strlen($argb) === 7 ? $argb : sprintf('rgb(%d %d %d / %d%%)', hexdec(substr($argb, 3, 2)), hexdec(substr($argb, 5, 2)), hexdec(substr($argb, 7, 2)), (int) round(hexdec(substr($argb, 1, 2)) / 2.55));
    gs(stripos($rule($selector), $css) !== false, "$selector has the packaged $css");
};
foreach (['light' => $light, 'dark' => $dark] as $skin => $c) {
    $same(".widget-$skin", $c['widget_card']);
    $same(".widget-$skin", $c['widget_ink']);
    $same(".widget-$skin .widget-tag", $c['widget_tag']);
    $same(".widget-$skin .widget-tag", $c['widget_tag_ink']);
    $same(".widget-$skin .widget-hint", $c['widget_muted']);
}
foreach (['.widget-violet' => ['start', 'end', 'ink'], '.widget-violet .widget-tag' => ['tag', 'tag_ink'], '.widget-violet .widget-hint' => ['muted']] as $selector => $names) foreach ($names as $n) $same($selector, $light["widget_violet_$n"]);
$layout = (string) file_get_contents("$res/layout/ayah_widget.xml");
gs(str_contains($layout, 'android:padding="18dp"') && str_contains($rule('.widget-card'), 'padding: 18px') && str_contains((string) file_get_contents("$res/drawable/widget_bg_violet.xml"), 'android:radius="28dp"') && str_contains($rule('.widget-card'), 'border-radius: 28px'), 'the packaged edges');

$arb = static fn (string $lang): array => json_decode((string) file_get_contents("$root/apps/mobile/lib/core/localization/arb/app_$lang.arb"), true);
foreach (['ar', 'en'] as $lang) {
    $words = widgetContentWords(['text_ar' => 'نص', 'text_en' => 'Text'], $lang);
    gs($words['tag'] === $arb($lang)['widgetFeaturedContent'] && $words['hint'] === $arb($lang)['widgetOpenContent'], "the app's own words in $lang");
}
gs(widgetContentWords(['title_ar' => 'عنوان', 'text_en' => 'Only English', 'source_ar' => 'مصدر'], 'ar') === ['tag' => 'عنوان · مصدر', 'text' => 'Only English', 'hint' => 'عرض المحتوى'], 'one language shows in both, as the app does');

$render = static function (string $surface, array $items): string { ob_start(); widgetSurfacePreview($surface, ['items' => $items]); return (string) ob_get_clean(); };
$android = $render('android', [['text_ar' => '<b>نص</b>', 'text_en' => 'One'], ['text_ar' => 'ثان', 'text_en' => 'Two']]);
gs(substr_count($android, 'class="widget-card') === 8 && str_contains($android, '&lt;b&gt;نص&lt;/b&gt;') && !str_contains($android, '<b>نص'), 'every item, both languages, as text');
gs(str_contains($render('android', []), 'آية اليوم كالمعتاد') && !str_contains($render('home', [['text_ar' => 'x']]), 'widget-card'), 'an empty list says what shows; Home is not drawn as a widget');

echo "campaign_surfaces_test passed\n";
