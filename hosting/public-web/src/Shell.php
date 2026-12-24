<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

/**
 * M6-02: the owner's identity inside the web app's first page and its install file, before any script runs. The build's own files are never written:
 * each answer starts from them, and a build this class does not recognise is refused whole, so that app-page.php sends it untouched.
 */
final class Shell
{
    public const ORIGIN = 'https://quran.abdulrahmanalsaeed.com';

    /** The identity without the pictures that are not on this server now: the built one shows in place of each. */
    public static function present(array $identity, string $root): array
    {
        $there = static fn (mixed $p): bool => is_array($p) && preg_match('#^/uploads/m3/m-[a-f0-9]{32}\.(?:png|jpg|webp)$#D', (string) ($p['path'] ?? '')) === 1 && is_file($root . $p['path']);
        foreach (['logoLight', 'logoDark', 'favicon', 'apple', 'share'] as $key) {
            $identity[$key] = $there($identity[$key] ?? null) ? $identity[$key] : null;
        }
        foreach (['icons', 'maskable'] as $key) {
            $all = $identity[$key] ?? [];
            // Two sizes of one icon, or none: half a set would mix two identities on one phone.
            $identity[$key] = array_filter($all, $there) === $all ? $all : [];
        }
        return $identity;
    }

    public static function html(string $index, array $identity): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $path = static fn (string $key): ?string => $identity[$key]['path'] ?? null;
        $index = self::swap('/(<meta name="theme-color" content=")[^"]*/', $identity['theme'], $index);
        if ($path('share') !== null) {
            $index = self::swap('/(<meta property="og:image" content=")[^"]*/', $e(self::ORIGIN . $path('share')), $index);
        }
        if ($path('apple') !== null) {
            $index = self::swap('/(<link rel="apple-touch-icon" href=")[^"]*/', $e($path('apple')), $index);
        }
        if ($path('favicon') !== null) {
            $index = self::swap('/(<link rel="icon" type="image\/png" href=")[^"]*/', $e($path('favicon')), $index);
        }
        foreach (['light' => '/(:root \{ )--bg: #[0-9a-fA-F]{6}; --ink: #[0-9a-fA-F]{6}; --muted: #[0-9a-fA-F]{6};(?= \}\n    @media)/', 'dark' => '/(prefers-color-scheme: dark\) \{\s*:root \{ )--bg: #[0-9a-fA-F]{6}; --ink: #[0-9a-fA-F]{6}; --muted: #[0-9a-fA-F]{6};/'] as $mode => $pattern) {
            $c = $identity['loader'][$mode];
            $index = self::swap($pattern, "--bg: {$c['background']}; --ink: {$c['ink']}; --muted: {$c['ink']};", $index);
        }
        [$light, $dark] = [$path('logoLight'), $path('logoDark')];
        if ($light !== null || $dark !== null) {
            $light ??= $dark;
            $picture = '<picture>' . ($dark === null || $dark === $light ? '' : '<source media="(prefers-color-scheme: dark)" srcset="' . $e($dark) . '">') . '<img src="' . $e($light) . '" alt="مدار الهدى"></picture>';
            $index = self::swap('/(<div id="madar-loading"[^>]*>\s*)<img [^>]*>/', $picture, $index);
        }
        return $index;
    }

    /** Icons and colours only. The name, the start address and the scope decide which installed app this is, and stay as they were built. */
    public static function manifest(string $json, array $identity): string
    {
        $manifest = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (($manifest['start_url'] ?? null) !== '/home' || ($manifest['scope'] ?? null) !== '/' || !is_array($manifest['icons'] ?? null)) {
            throw new \UnexpectedValueException('Unknown install file');
        }
        $manifest['theme_color'] = $identity['theme'];
        $manifest['background_color'] = $identity['loader']['light']['background'];
        foreach (['any' => 'icons', 'maskable' => 'maskable'] as $purpose => $key) {
            if (($identity[$key] ?? []) === []) {
                continue;
            }
            // The built icons of the same purpose go: a phone would otherwise choose between the old identity and the new one.
            $manifest['icons'] = array_values(array_filter($manifest['icons'], static fn (array $i): bool => ($i['purpose'] ?? 'any') !== $purpose));
            foreach ($identity[$key] as $icon) {
                $manifest['icons'][] = ['src' => $icon['path'], 'sizes' => $icon['width'] . 'x' . $icon['height'], 'type' => 'image/png'] + ($purpose === 'any' ? [] : ['purpose' => $purpose]);
            }
        }
        return json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }

    private static function swap(string $pattern, string $value, string $text): string
    {
        $text = preg_replace_callback($pattern, static fn (array $m): string => $m[1] . $value, str_replace("\r\n", "\n", $text), -1, $count);
        if ($count !== 1 || $text === null) {
            throw new \UnexpectedValueException('Unknown app page');
        }
        return $text;
    }
}
