<?php
declare(strict_types=1);

/*
 * M2 Design Studio approved brand assets (M2-R03-03).
 *
 * Official prepared packages carry the generated m2-brand-assets.php resource
 * (built automatically from design/brand by hosting/build_m2_assets.py). The
 * runtime never reads repository paths, never accepts user-supplied SVG, and
 * degrades safely when the resource or an entry is missing/corrupted.
 */

const M2_DESIGN_ASSET_MAX_BYTES = 262144;

function m2ThemeAssetSchema(): array
{
    return [
        'icon-master.svg' => ['role' => 'primary-mark', 'keys' => ['role','mode'], 'mode' => ['light','dark'], 'locale' => null],
        'icon-monochrome.svg' => ['role' => 'themed-mark', 'keys' => ['role','mode'], 'mode' => ['monochrome'], 'locale' => null],
        'wordmark-ar.svg' => ['role' => 'wordmark', 'keys' => ['role','locale'], 'locale' => 'ar'],
        'wordmark-en.svg' => ['role' => 'wordmark', 'keys' => ['role','locale'], 'locale' => 'en'],
    ];
}

/** Verify a bundle/asset structure and its digest; returns verified raw bytes or throws a safe reason. */
function m2BrandAssetVerifyBundle(mixed $bundle, string $asset): array
{
    $schema = m2ThemeAssetSchema();
    if (!isset($schema[$asset])) throw new InvalidArgumentException('أصل تصميم غير مدعوم.');
    if (!is_array($bundle) || ($bundle['schemaVersion'] ?? null) !== 1 || !is_array($bundle['assets'] ?? null)) {
        throw new RuntimeException('حزمة أصول الإدارة تالفة أو غير متوافقة.');
    }
    $sourceDigest = $bundle['sourceDigest'] ?? null;
    $parts = [];
    foreach ($bundle['assets'] as $name => $entry) {
        if (!is_string($name) || !is_array($entry) || !is_int($entry['bytes'] ?? null) || !is_string($entry['sha256'] ?? null) ||
            !is_string($entry['base64'] ?? null)) {
            throw new RuntimeException('حزمة أصول الإدارة تالفة.');
        }
        $parts[] = $name . ':' . $entry['sha256'] . ':' . $entry['bytes'];
    }
    if (!is_string($sourceDigest) || preg_match('/^[a-f0-9]{64}$/D', $sourceDigest) !== 1 || !hash_equals($sourceDigest, hash('sha256', implode("\n", $parts)))) {
        throw new RuntimeException('بصمة حزمة أصول الإدارة لا تطابق المحتوى.');
    }
    if (!array_key_exists($asset, $bundle['assets'])) {
        throw new RuntimeException('الأصل غير موجود في حزمة الإدارة.');
    }
    $entry = $bundle['assets'][$asset];
    $bytes = $entry['bytes'];
    $sha = $entry['sha256'];
    $b64 = $entry['base64'];
    if ($bytes < 1 || $bytes > M2_DESIGN_ASSET_MAX_BYTES) throw new RuntimeException('حجم أصل التصميم خارج الحد.');
    if (preg_match('/^[a-f0-9]{64}$/D', $sha) !== 1) throw new RuntimeException('بصمة أصل التصميم غير صالحة.');
    $raw = base64_decode($b64, true);
    if (!is_string($raw) || strlen($raw) !== $bytes || !hash_equals($sha, hash('sha256', $raw))) {
        throw new RuntimeException('أصل التصميم المضمن تالف (فشل التحقق من الحجم/البصمة).');
    }
    $unsafe = preg_match('/<\?php|<script|<!ENTITY|javascript:|\son[a-z]+\s*=|\bhref\s*=\s*["\']\s*(?:https?:|\/\/)/i', $raw) === 1;
    if ($unsafe || !str_contains(strtolower($raw), '<svg')) throw new RuntimeException('الأصل ليس SVG محليًا آمنًا للمعاينة.');
    return ['raw' => $raw, 'bytes' => $bytes, 'sha256' => $sha];
}

/** Return verified raw bytes for a compiled asset or throw a safe reason. */
function m2BrandAssetRaw(string $asset): array
{
    $schema = m2ThemeAssetSchema();
    if (!isset($schema[$asset])) throw new InvalidArgumentException('أصل تصميم غير مدعوم.');
    if (!function_exists('m2BrandAssetBundle')) {
        throw new RuntimeException('حزمة أصول الإدارة غير مضمنة في هذه النسخة.');
    }
    return m2BrandAssetVerifyBundle(m2BrandAssetBundle(), $asset);
}

function m2ThemeAssetInfo(string $asset): array
{
    $schema = m2ThemeAssetSchema();
    if (!isset($schema[$asset])) throw new InvalidArgumentException('أصل تصميم غير مدعوم.');
    $out = ['asset' => $asset, 'role' => $schema[$asset]['role'], 'source' => 'compiled-package',
        'exists' => false, 'safe' => false, 'bytes' => null, 'sha256' => null, 'preview' => null, 'reason' => 'الأصل غير متاح في هذه النسخة.'];
    if (function_exists('m2BrandAssetBundle')) {
        try {
            $bundle = m2BrandAssetBundle();
            if (is_array($bundle) && is_array($bundle['assets'] ?? null) && array_key_exists($asset, $bundle['assets'])) {
                $out['exists'] = true;
                $verified = m2BrandAssetVerifyBundle($bundle, $asset);
                $out['bytes'] = $verified['bytes'];
                $out['sha256'] = $verified['sha256'];
                $out['safe'] = true;
                $out['preview'] = 'data:image/svg+xml;base64,' . base64_encode($verified['raw']);
                $out['reason'] = null;
            }
        } catch (Throwable $failure) {
            $out['reason'] = $failure instanceof RuntimeException ? $failure->getMessage() : 'الأصل غير متاح للمعاينة الآمنة.';
        }
    }
    return $out;
}

function m2ThemeSupportedAssets(): array
{
    $out = [];
    foreach (array_keys(m2ThemeAssetSchema()) as $asset) $out[$asset] = m2ThemeAssetInfo($asset);
    return $out;
}

/** Raw bytes of a verified, packaged brand SVG for the private same-origin preview endpoint. */
function m2ThemeAssetSvg(string $asset): string
{
    $verified = m2BrandAssetRaw($asset);
    return $verified['raw'];
}
