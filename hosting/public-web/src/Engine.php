<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

/** One digest for everything that draws a page: the dashboard compares its copy with the site's, and the style sheet's address carries it. */
final class Engine
{
    /** In the order they need each other: the dashboard's copy is these files one after another. */
    public const FILES = ['src/Content.php', 'src/Registry.php', 'src/Seo.php', 'src/Sitemap.php', 'src/Store.php', 'src/Shell.php', 'src/Shared.php', 'src/Legal.php', 'src/Help.php', 'src/Blocks.php', 'src/Site.php', 'src/Renderer.php', 'src/Catalog/ReviewedCatalog.php', 'src/Catalog/PublishedLibrary.php', 'src/Catalog/EditorialFeeds.php', 'src/Articles.php', 'src/Engine.php', 'site.css'];

    public static function version(string $folder): string
    {
        $hash = hash_init('sha256');
        foreach (self::FILES as $name) {
            $text = is_file("$folder/$name") ? (string) file_get_contents("$folder/$name") : '';
            hash_update($hash, $name . "\n" . str_replace("\r\n", "\n", $text) . "\n");
        }
        return substr(hash_final($hash), 0, 16);
    }
}
