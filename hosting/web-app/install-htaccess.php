<?php
declare(strict_types=1);
/*
 * Puts the web-app block at the top of public_html/.htaccess, replacing an
 * earlier copy of the block and keeping every other rule (Hostinger's own,
 * HTTPS redirects, caching) as it is. Usage:
 *   php install-htaccess.php <public_html/.htaccess> <root.htaccess block>
 * Prints "changed" or "unchanged".
 */
const MADAR_BLOCK_BEGIN = '# BEGIN Madar web app';
const MADAR_BLOCK_END = '# END Madar web app';

function madarMergeHtaccess(string $current, string $block): string
{
    $block = trim(str_replace("\r\n", "\n", $block));
    if (!str_starts_with($block, MADAR_BLOCK_BEGIN) || !str_ends_with($block, MADAR_BLOCK_END)) {
        throw new InvalidArgumentException('The block must start and end with its markers.');
    }
    $current = str_replace("\r\n", "\n", $current);
    $start = strpos($current, MADAR_BLOCK_BEGIN);
    if ($start !== false) {
        $end = strpos($current, MADAR_BLOCK_END, $start);
        if ($end === false) throw new InvalidArgumentException('An earlier block has no end marker.');
        $current = substr($current, 0, $start) . substr($current, $end + strlen(MADAR_BLOCK_END));
    }
    $rest = trim($current);
    return $block . "\n" . ($rest === '' ? '' : "\n" . $rest . "\n");
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    [$target, $source] = [$argv[1] ?? '', $argv[2] ?? ''];
    if ($target === '' || $source === '' || is_link($target)) {
        fwrite(STDERR, "usage: install-htaccess.php <target .htaccess> <block>\n");
        exit(2);
    }
    $current = is_file($target) ? (string) file_get_contents($target) : '';
    $next = madarMergeHtaccess($current, (string) file_get_contents($source));
    if ($next === str_replace("\r\n", "\n", $current)) {
        echo "unchanged\n";
        exit(0);
    }
    $temporary = $target . '.madar-next';
    file_put_contents($temporary, $next, LOCK_EX);
    chmod($temporary, 0644);
    rename($temporary, $target);
    echo "changed\n";
}
