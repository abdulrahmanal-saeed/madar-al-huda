<?php
declare(strict_types=1);
// Phone layout and colour modes of the dashboard: static checks on its stylesheet, script and page head.
function st(bool $ok, string $m): void { if (!$ok) throw new RuntimeException('FAILED: ' . $m); }
$admin = __DIR__ . '/../admin/';
$css = file_get_contents($admin . 'dashboard.css');
$js = file_get_contents($admin . 'admin.js');
$index = file_get_contents($admin . 'index.php');

// Dark mode is complete: every colour token of the light mode is set again for the chosen dark mode
// and for the system's dark mode, so nothing keeps a light colour on a dark page.
$block = static function (string $selector) use ($css): array {
    $start = strpos($css, $selector);
    st($start !== false, "{$selector} present");
    $open = strpos($css, '{', $start);
    $depth = 0;
    for ($i = $open; $i < strlen($css); $i++) {
        if ($css[$i] === '{') $depth++;
        if ($css[$i] === '}' && --$depth === 0) break;
    }
    preg_match_all('/--([a-z0-9-]+)\s*:/', substr($css, $open, $i - $open), $m);
    return $m[1];
};
$colour = static fn (string $name): bool => !in_array($name, ['madar-body'], true);
$light = array_filter($block(':root {'), $colour);
$chosen = $block(':root[data-theme="dark"] {');
$system = $block(':root:not([data-theme="light"]) {');
$skip = ['coral', 'night', 'night-raised']; // the night bar and its accent are the same in both modes
foreach ($light as $token) {
    if (in_array($token, $skip, true)) continue;
    st(in_array($token, $chosen, true), "--{$token} set for the chosen dark mode");
    st(in_array($token, $system, true), "--{$token} set for the system's dark mode");
}
// The knowledge graph drawing follows the mode.
$catalog = file_get_contents($admin . 'catalog-admin.php');
st(str_contains($catalog, 'class="graph-label"') && str_contains($css, '.graph-label { fill: var(--ink); }'), 'graph labels in the text colour');
st(str_contains($index, 'name="theme-color"') && str_contains($index, 'name="color-scheme" content="light dark"'), 'page head declares both modes');

// Phone: the areas in a bar fixed at the bottom, clear of the home indicator, the page padded above it.
$phone = substr($css, strrpos($css, '@media (max-width: 43rem)'));
st(str_contains($phone, '.rail { position: fixed;') && str_contains($phone, 'inset-block-end: 0'), 'bottom bar');
st(str_contains($phone, 'env(safe-area-inset-bottom)') && str_contains($index, 'viewport-fit=cover'), 'safe area');
st(str_contains($phone, 'body { padding-block-end:'), 'content clears the bar');
st(str_contains($phone, '.sidebar[data-collapsed] .subnav { display: none; }'), 'the area menu folds under «الأقسام», the bar stays');
// Tables become cards with each cell named by its column.
st(str_contains($phone, 'table[data-cards] td::before { content: attr(data-label);'), 'cards show column names');
st(str_contains($js, "table.dataset.cards = ''") && str_contains($js, 'cell.dataset.label = heads[index]'), 'script names the cells');
echo "admin mobile and colour mode tests passed\n";
