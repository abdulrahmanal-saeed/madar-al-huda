<?php
declare(strict_types=1);

require_once __DIR__ . '/cloud-vault.php';

/*
 * Google Drive REST v3 client for the personal backup account (OAuth).
 * This is fully separate from academy-drive.php (service account, readonly).
 *
 * Tokens are stored encrypted-at-rest by the server's filesystem permissions
 * inside .madar-admin/cloud/oauth.json (0600). Client secrets are stored in
 * cloud-config.json (0600) - never in git.
 */

const CLOUD_DRIVE_AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
const CLOUD_DRIVE_TOKEN_URL = 'https://oauth2.googleapis.com/token';
const CLOUD_DRIVE_API = 'https://www.googleapis.com/drive/v3';
const CLOUD_DRIVE_UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
const CLOUD_DRIVE_SCOPE = 'https://www.googleapis.com/auth/drive.file';
const CLOUD_DRIVE_FOLDER_MIME = 'application/vnd.google-apps.folder';

function cloudConfig(): array
{
    return cloudReadJson(cloudConfigPath('config.json')) ?? [];
}

function cloudSaveConfig(array $patch): array
{
    $config = cloudConfig();
    foreach ($patch as $k => $v) {
        if ($v === null) unset($config[$k]); else $config[$k] = $v;
    }
    $config['updated_at'] = time();
    cloudWriteJsonAtomic(cloudConfigPath('config.json'), $config);
    return $config;
}

function cloudOauthPath(): string { return cloudConfigPath('oauth.json'); }

function cloudOauth(): ?array
{
    $data = cloudReadJson(cloudOauthPath());
    return is_array($data) && !empty($data['refresh_token']) ? $data : null;
}

function cloudSaveOauth(array $data): void
{
    $data['updated_at'] = time();
    cloudWriteJsonAtomic(cloudOauthPath(), $data);
}

function cloudClearOauth(): void
{
    $p = cloudOauthPath();
    if (is_file($p)) @unlink($p);
}

function cloudClientId(): string { return trim((string) (cloudConfig()['client_id'] ?? '')); }
function cloudClientSecret(): string { return trim((string) (cloudConfig()['client_secret'] ?? '')); }
function cloudRedirectUri(): string
{
    $cfg = trim((string) (cloudConfig()['redirect_uri'] ?? ''));
    if ($cfg !== '') return $cfg;
    $host = $_SERVER['HTTP_HOST'] ?? 'quran.abdulrahmanalsaeed.com';
    $host = preg_replace('/[^a-z0-9.:-]/i', '', (string) $host);
    return 'https://' . $host . '/admin/?cloud_oauth=callback';
}

function cloudConfigured(): bool
{
    return cloudClientId() !== '' && cloudClientSecret() !== '';
}

function cloudConnected(): bool
{
    return cloudOauth() !== null;
}

function cloudHttp(string $method, string $url, array $headers = [], ?string $body = null, ?string $contentType = null, int $timeout = 60): array
{
    $ch = curl_init($url);
    if ($ch === false) throw new RuntimeException('HTTP client could not be initialized');
    $respHeaders = [];
    $outHeaders = [];
    foreach ($headers as $k => $v) $outHeaders[] = $k . ': ' . $v;
    if ($contentType !== null) $outHeaders[] = 'Content-Type: ' . $contentType;
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$respHeaders): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            return strlen($line);
        },
        CURLOPT_HTTPHEADER => $outHeaders,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('HTTP request failed: ' . $err);
    return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $raw];
}

function cloudJsonRequest(string $method, string $url, array $headers = [], ?array $payload = null, int $timeout = 60): array
{
    $body = $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $res = cloudHttp($method, $url, array_merge(['Accept' => 'application/json'], $headers), $body, $payload === null ? null : 'application/json; charset=utf-8', $timeout);
    $json = json_decode($res['body'], true);
    $res['json'] = is_array($json) ? $json : null;
    return $res;
}

function cloudOauthStart(string $state, string $codeVerifier): string
{
    if (!cloudConfigured()) throw new RuntimeException('Cloud OAuth client is not configured');
    $challenge = cloudB64(hash('sha256', $codeVerifier, true));
    $query = http_build_query([
        'client_id' => cloudClientId(),
        'redirect_uri' => cloudRedirectUri(),
        'response_type' => 'code',
        'scope' => CLOUD_DRIVE_SCOPE,
        'access_type' => 'offline',
        'prompt' => 'consent select_account',
        'state' => $state,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ], '', '&', PHP_QUERY_RFC3986);
    return CLOUD_DRIVE_AUTH_URL . '?' . $query;
}

function cloudOauthErrorCode(mixed $code): string
{
    $known = ['invalid_client','invalid_grant','unauthorized_client','invalid_request','invalid_scope','access_denied','server_error','temporarily_unavailable'];
    return is_string($code) && in_array($code, $known, true) ? $code : 'unknown';
}

function cloudOauthExchange(string $code, string $codeVerifier): array
{
    $res = cloudHttp('POST', CLOUD_DRIVE_TOKEN_URL, ['Accept' => 'application/json'], http_build_query([
        'client_id' => cloudClientId(),
        'client_secret' => cloudClientSecret(),
        'code' => $code,
        'code_verifier' => $codeVerifier,
        'grant_type' => 'authorization_code',
        'redirect_uri' => cloudRedirectUri(),
    ], '', '&', PHP_QUERY_RFC3986), 'application/x-www-form-urlencoded', 30);
    $json = json_decode($res['body'], true);
    if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($json)) {
        throw new RuntimeException('Google OAuth exchange rejected: ' . cloudOauthErrorCode($json['error'] ?? null) . ' HTTP ' . sprintf('%03d', $res['status']));
    }
    if (empty($json['refresh_token'])) throw new RuntimeException('Google OAuth returned no refresh token');
    if (empty($json['access_token'])) throw new RuntimeException('Google OAuth returned no access token');
    $token = [
        'refresh_token' => (string) $json['refresh_token'],
        'access_token' => (string) ($json['access_token'] ?? ''),
        'expires_at' => time() + max(60, (int) ($json['expires_in'] ?? 3600) - 60),
        'scope' => (string) ($json['scope'] ?? ''),
        'token_type' => (string) ($json['token_type'] ?? 'Bearer'),
        'connected_at' => time(),
    ];
    // Confirm the API and account before replacing an existing valid connection.
    $about = cloudJsonRequest('GET', CLOUD_DRIVE_API . '/about?fields=user(emailAddress,displayName),storageQuota(limit,usage,usageInDrive)', [
        'Authorization' => 'Bearer ' . $token['access_token'],
    ], null, 20);
    if ($about['status'] < 200 || $about['status'] >= 300) {
        throw new RuntimeException('Google Drive account verification failed HTTP ' . sprintf('%03d', $about['status']));
    }
    $email = $about['json']['user']['emailAddress'] ?? null;
    if (!is_string($email) || $email === '') throw new RuntimeException('Google Drive account verification failed');
    cloudSaveOauth($token);
    cloudSaveConfig(['account_email' => $email, 'account_name' => (string)($about['json']['user']['displayName'] ?? ''), 'last_about' => $about['json']]);
    return $token;
}

function cloudRefreshAccessToken(bool $force = false): string
{
    $oauth = cloudOauth();
    if ($oauth === null) throw new RuntimeException('Google Drive is not connected');
    $access = (string) ($oauth['access_token'] ?? '');
    $expires = (int) ($oauth['expires_at'] ?? 0);
    if (!$force && $access !== '' && $expires > time() + 60) return $access;
    $res = cloudHttp('POST', CLOUD_DRIVE_TOKEN_URL, ['Accept' => 'application/json'], http_build_query([
        'client_id' => cloudClientId(),
        'client_secret' => cloudClientSecret(),
        'refresh_token' => (string) $oauth['refresh_token'],
        'grant_type' => 'refresh_token',
    ], '', '&', PHP_QUERY_RFC3986), 'application/x-www-form-urlencoded', 30);
    $json = json_decode($res['body'], true);
    if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($json) || empty($json['access_token'])) {
        throw new RuntimeException('Google OAuth refresh rejected: ' . cloudOauthErrorCode($json['error'] ?? null) . ' HTTP ' . sprintf('%03d', $res['status']));
    }
    $oauth['access_token'] = (string) $json['access_token'];
    $oauth['expires_at'] = time() + max(60, (int) ($json['expires_in'] ?? 3600) - 60);
    if (!empty($json['scope'])) $oauth['scope'] = (string) $json['scope'];
    cloudSaveOauth($oauth);
    return $oauth['access_token'];
}

function cloudFetchAccountEmail(string $accessToken): ?string
{
    try {
        $res = cloudJsonRequest('GET', CLOUD_DRIVE_API . '/about?fields=user(emailAddress,displayName),storageQuota(limit,usage,usageInDrive)', [
            'Authorization' => 'Bearer ' . $accessToken,
        ], null, 20);
        if ($res['status'] >= 200 && $res['status'] < 300 && is_array($res['json'])) {
            $email = (string) ($res['json']['user']['emailAddress'] ?? '');
            if ($email !== '') {
                cloudSaveConfig(['account_email' => $email, 'account_name' => (string) ($res['json']['user']['displayName'] ?? ''), 'last_about' => $res['json']]);
                return $email;
            }
        }
    } catch (Throwable $e) { /* non-fatal */ }
    return null;
}

function cloudDisconnect(): void
{
    $oauth = cloudOauth();
    if ($oauth && !empty($oauth['refresh_token'])) {
        try {
            cloudHttp('POST', 'https://oauth2.googleapis.com/revoke', ['Accept' => 'application/json'], http_build_query(['token' => $oauth['refresh_token']]), 'application/x-www-form-urlencoded', 15);
        } catch (Throwable $e) { /* best effort */ }
    }
    cloudClearOauth();
    cloudSaveConfig(['account_email' => null, 'account_name' => null, 'last_about' => null]);
}
