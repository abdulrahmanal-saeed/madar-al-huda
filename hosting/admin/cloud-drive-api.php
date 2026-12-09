<?php
declare(strict_types=1);

require_once __DIR__ . '/cloud-oauth.php';

/*
 * Google Drive REST v3 operations for the connected personal account.
 * All calls use the OAuth access token from cloud-oauth.php.
 * Uploads use resumable upload for large files and simple upload for small.
 */

function cloudDriveHeaders(): array
{
    return ['Authorization' => 'Bearer ' . cloudRefreshAccessToken(), 'Accept' => 'application/json'];
}

function cloudDriveRequest(string $method, string $url, ?array $payload = null, int $timeout = 60): array
{
    $res = cloudJsonRequest($method, $url, cloudDriveHeaders(), $payload, $timeout);
    if ($res['status'] === 401) {
        // one retry with fresh token
        $res = cloudJsonRequest($method, $url, ['Authorization' => 'Bearer ' . cloudRefreshAccessToken(true), 'Accept' => 'application/json'], $payload, $timeout);
    }
    return $res;
}

function cloudDriveAssert(array $res, string $action): array
{
    if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($res['json'])) {
        $msg = is_array($res['json'] ?? null) ? (string) ($res['json']['error']['message'] ?? $res['json']['error_description'] ?? $res['body']) : substr((string) $res['body'], 0, 300);
        throw new RuntimeException($action . ' failed (' . $res['status'] . '): ' . $msg);
    }
    return $res['json'];
}

function cloudDriveFindFolder(string $name, ?string $parentId = null): ?array
{
    $q = "mimeType='" . CLOUD_DRIVE_FOLDER_MIME . "' and name='" . str_replace("'", "\\'", $name) . "' and trashed=false";
    if ($parentId !== null) $q .= " and '" . str_replace("'", "\\'", $parentId) . "' in parents";
    $url = CLOUD_DRIVE_API . '/files?' . http_build_query(['q' => $q, 'fields' => 'files(id,name,parents)', 'pageSize' => 10, 'spaces' => 'drive']);
    $json = cloudDriveAssert(cloudDriveRequest('GET', $url), 'Drive folder lookup');
    $files = is_array($json['files'] ?? null) ? $json['files'] : [];
    return $files[0] ?? null;
}

function cloudDriveEnsureFolder(string $name, ?string $parentId = null): string
{
    $found = cloudDriveFindFolder($name, $parentId);
    if ($found && !empty($found['id'])) return (string) $found['id'];
    $meta = ['name' => $name, 'mimeType' => CLOUD_DRIVE_FOLDER_MIME];
    if ($parentId !== null) $meta['parents'] = [$parentId];
    $json = cloudDriveAssert(cloudDriveRequest('POST', CLOUD_DRIVE_API . '/files?fields=id,name', $meta), 'Drive folder create');
    return (string) $json['id'];
}

/** Ensure a nested path like ["A","B","C"] exists; returns leaf folder id. */
function cloudDriveEnsurePath(array $parts): string
{
    $parent = null;
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part === '') continue;
        $parent = cloudDriveEnsureFolder($part, $parent);
    }
    if ($parent === null) throw new RuntimeException('Invalid Drive path');
    return $parent;
}

function cloudDriveAbout(): array
{
    $url = CLOUD_DRIVE_API . '/about?fields=user(emailAddress,displayName),storageQuota(limit,usage,usageInDrive,usageInDriveTrash)';
    $json = cloudDriveAssert(cloudDriveRequest('GET', $url), 'Drive about');
    cloudSaveConfig(['account_email' => (string) ($json['user']['emailAddress'] ?? cloudConfig()['account_email'] ?? ''), 'account_name' => (string) ($json['user']['displayName'] ?? ''), 'last_about' => $json, 'last_about_at' => time()]);
    return $json;
}

/** Small file upload (<= 5MB). */
function cloudDriveUploadSmall(string $localPath, string $name, string $parentId, string $mime = 'application/octet-stream', array $props = []): array
{
    $body = file_get_contents($localPath);
    if (!is_string($body)) throw new RuntimeException('Local file could not be read');
    $meta = ['name' => $name, 'parents' => [$parentId]];
    if ($props) $meta['appProperties'] = $props;
    $boundary = 'madar' . bin2hex(random_bytes(8));
    $payload = "--$boundary\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n" . json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        . "\r\n--$boundary\r\nContent-Type: $mime\r\n\r\n" . $body . "\r\n--$boundary--";
    $res = cloudHttp('POST', CLOUD_DRIVE_UPLOAD . '?uploadType=multipart&fields=id,name,size,md5Checksum,appProperties', cloudDriveHeaders(), $payload, 'multipart/related; boundary=' . $boundary, 120);
    $json = json_decode($res['body'], true);
    if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($json)) throw new RuntimeException('Drive upload failed (' . $res['status'] . '): ' . substr($res['body'], 0, 300));
    return $json;
}

function cloudDriveGenerateId(): string
{
    $r = cloudDriveAssert(cloudDriveRequest('GET', CLOUD_DRIVE_API . '/files/generateIds?count=1&space=drive&type=files'), 'Drive ID reservation');
    $id = $r['ids'][0] ?? null;
    if (!is_string($id) || $id === '') throw new RuntimeException('Drive ID reservation returned no ID');
    return $id;
}

function cloudDriveFileMetadata(string $id): ?array
{
    $r = cloudDriveRequest('GET', CLOUD_DRIVE_API . '/files/' . rawurlencode($id) . '?fields=id,name,size,trashed,appProperties,parents');
    if ($r['status'] === 404) return null;
    return cloudDriveAssert($r, 'Drive file metadata');
}

/** Resumable upload for large files. Returns Drive file resource. */
function cloudDriveUploadResumable(string $localPath, string $name, string $parentId, string $mime = 'application/octet-stream', array $props = [], ?callable $progress = null, ?string $reservedId = null): array
{
    $size = filesize($localPath);
    if (!is_int($size) || $size < 0) throw new RuntimeException('Local file size unknown');
    $meta = ['name' => $name, 'parents' => [$parentId]];
    if ($reservedId !== null) $meta['id'] = $reservedId;
    if ($props) $meta['appProperties'] = $props;
    $start = cloudHttp('POST', CLOUD_DRIVE_UPLOAD . '?uploadType=resumable&fields=id,name,size,md5Checksum,appProperties', array_merge(cloudDriveHeaders(), [
        'X-Upload-Content-Type' => $mime,
        'X-Upload-Content-Length' => (string) $size,
    ]), json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json; charset=UTF-8', 60);
    if ($start['status'] === 409 && $reservedId !== null) {
        $existing = cloudDriveFileMetadata($reservedId);
        if ($existing !== null) return $existing;
    }
    if ($start['status'] < 200 || $start['status'] >= 300) throw new RuntimeException('Drive resumable start failed (' . $start['status'] . '): ' . substr($start['body'], 0, 300));
    $session = $start['headers']['location'] ?? $start['headers']['Location'] ?? null;
    if (!is_string($session) || $session === '') {
        // header lookup case-insensitive done in cloudHttp; try scan
        foreach ($start['headers'] as $k => $v) { if (strtolower($k) === 'location') { $session = $v; break; } }
    }
    if (!is_string($session) || $session === '') throw new RuntimeException('Drive resumable session URL missing');

    $fh = @fopen($localPath, 'rb');
    if ($fh === false) throw new RuntimeException('Local file could not be read');
    try {
        $offset = 0;
        $chunk = 8 * 1024 * 1024; // 8MB (multiple of 256KB)
        while ($offset < $size) {
            $len = min($chunk, $size - $offset);
            fseek($fh, $offset);
            $data = fread($fh, $len);
            if (!is_string($data) || strlen($data) !== $len) throw new RuntimeException('Local file read failed during upload');
            $end = $offset + $len - 1;
            $res = cloudHttp('PUT', $session, [
                'Content-Length' => (string) $len,
                'Content-Range' => 'bytes ' . $offset . '-' . $end . '/' . $size,
            ], $data, $mime, 300);
            if ($res['status'] === 200 || $res['status'] === 201) {
                $json = json_decode($res['body'], true);
                if (!is_array($json) || empty($json['id'])) throw new RuntimeException('Drive upload completed but response was invalid');
                if ($progress) $progress($size, $size);
                return $json;
            }
            if ($res['status'] === 308) {
                $range = $res['headers']['range'] ?? '';
                if (is_string($range) && preg_match('/bytes=0-(\d+)/', $range, $m)) {
                    $offset = ((int) $m[1]) + 1;
                } else {
                    throw new RuntimeException('Drive upload did not acknowledge a byte range; safe retry required');
                }
                if ($offset <= $end - $len + 1 || $offset > $size) throw new RuntimeException('Drive upload did not advance; safe retry required');
                if ($progress) $progress($offset, $size);
                continue;
            }
            throw new RuntimeException('Drive upload failed (' . $res['status'] . '): ' . substr($res['body'], 0, 300));
        }
    } finally {
        fclose($fh);
    }
    throw new RuntimeException('Drive upload did not complete');
}

function cloudDriveDownload(string $fileId, string $destPath): int
{
    $url = CLOUD_DRIVE_API . '/files/' . rawurlencode($fileId) . '?alt=media';
    $fh = @fopen($destPath, 'wb');
    if ($fh === false) throw new RuntimeException('Destination file could not be created');
    $ch = curl_init($url);
    if ($ch === false) { fclose($fh); throw new RuntimeException('HTTP client could not be initialized'); }
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . cloudRefreshAccessToken()],
        CURLOPT_FILE => $fh,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 900,
        CURLOPT_CONNECTTIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $ok = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    fflush($fh);
    fclose($fh);
    if ($ok === false || $status < 200 || $status >= 300) {
        @unlink($destPath);
        throw new RuntimeException('Drive download failed (' . $status . '): ' . $err);
    }
    $size = filesize($destPath);
    return is_int($size) ? $size : 0;
}

function cloudDriveDelete(string $fileId): void
{
    $res = cloudDriveRequest('DELETE', CLOUD_DRIVE_API . '/files/' . rawurlencode($fileId));
    if ($res['status'] !== 204 && $res['status'] !== 200 && $res['status'] !== 404) {
        cloudDriveAssert($res, 'Drive delete');
    }
}
