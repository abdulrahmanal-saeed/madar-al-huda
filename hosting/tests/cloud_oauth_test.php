<?php
declare(strict_types=1);
// Offline tests: a private temporary directory, synthetic credentials, no Google requests.
require __DIR__ . '/../admin/cloud-admin.php';
function storage(): string {
    static $path;
    if ($path === null) {
        $path = sys_get_temp_dir() . '/madar-oauth-test-' . bin2hex(random_bytes(8));
        mkdir($path, 0700, true);
    }
    return $path;
}
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function rejects(callable $fn, string $message): void {
    try { $fn(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException($message);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$owner = ['id'=>1,'role'=>'owner'];
$_SESSION = [];
$uri = 'https://quran.abdulrahmanalsaeed.com/admin/?cloud_oauth=callback';
$client = '123-example.apps.googleusercontent.com';
$_POST = ['client_id'=>$client,'client_secret'=>'synthetic-not-a-real-secret','redirect_uri'=>$uri];
$r = cloudHandleAction($db, 'cloud_connect', $owner);
check($r['redirect'] === '/admin/?section=cloud&cloud_oauth=authorize', 'POST must redirect internally');
$url = cloudPendingAuthorizationUrl($owner);
check(parse_url($url, PHP_URL_HOST) === 'accounts.google.com', 'Google authorization host');
parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
check($q['redirect_uri'] === $uri && $q['client_id'] === $client, 'correct OAuth configuration');
check($q['scope'] === CLOUD_DRIVE_SCOPE && $q['access_type'] === 'offline', 'least privilege and offline access');
check($q['code_challenge'] === cloudB64(hash('sha256', $_SESSION['cloud_oauth_pending']['verifier'], true)), 'PKCE');
check(!isset($q['client_secret']) && !isset($q['code_verifier']), 'no secrets in URL');
rejects(fn()=>cloudPendingAuthorizationUrl(['id'=>2,'role'=>'owner']), 'other owner cannot use pending attempt');
rejects(fn()=>cloudPendingAuthorizationUrl(['id'=>1,'role'=>'editor']), 'non-owner cannot authorize');
rejects(fn()=>cloudNormalizeRedirectUri('https://example.org/admin/?cloud_oauth=callback'), 'wrong redirect origin');
$_GET = ['cloud_oauth'=>'callback','state'=>'invalid','error'=>'access_denied'];
check(str_contains((string)cloudHandleOauthCallback($db,$owner), 'غير صالحة'), 'state must be checked before processing error');
check(isset($_SESSION['cloud_oauth_pending']), 'wrong state cannot consume attempt');
$_GET['state'] = $q['state'];
$_GET['error_description'] = 'untrusted text';
check(str_contains((string)cloudHandleOauthCallback($db,$owner), 'access_denied'), 'known denial code');
check(!isset($_SESSION['cloud_oauth_pending']), 'attempt consumed');
check(!str_contains((string)cloudHandleOauthCallback($db,$owner), 'access_denied'), 'replay rejected');
cloudBeginAuthorization($owner);
$_SESSION['cloud_oauth_pending']['created'] = time() - 901;
rejects(fn()=>cloudPendingAuthorizationUrl($owner), 'expired attempt rejected');
cloudBeginAuthorization($owner);
cloudSaveConfig(['client_id'=>'456-example.apps.googleusercontent.com']);
rejects(fn()=>cloudPendingAuthorizationUrl($owner), 'changed configuration rejected');
check(cloudOauthErrorCode('untrusted secret') === 'unknown', 'upstream errors sanitized');
check(!cloudConnected(), 'no tokens saved in offline test');
echo "cloud OAuth offline checks passed\n";
