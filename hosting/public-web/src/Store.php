<?php
declare(strict_types=1);

namespace Madar\PublicWeb;

/** The file the dashboard writes for the public site: {"sha256": digest of body, "body": "…json…"}. Nothing else of the private storage is read through it. */
final class Store
{
    private const MAX_BYTES = 4_194_304;

    public static function open(string $path): ?array
    {
        if (!is_file($path) || is_link($path) || filesize($path) > self::MAX_BYTES) {
            return null;
        }
        $file = json_decode((string) file_get_contents($path), true, 4);
        if (!is_array($file) || !is_string($file['body'] ?? null) || !is_string($file['sha256'] ?? null)
            || !hash_equals($file['sha256'], hash('sha256', $file['body']))) {
            return null;
        }
        $body = json_decode($file['body'], true, 32);
        return is_array($body) ? $body : null;
    }

    /** The published file, or the one before it when it is damaged. */
    public static function read(string $folder): ?array
    {
        return self::open($folder . '/live.json') ?? self::open($folder . '/previous.json');
    }
}
