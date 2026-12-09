<?php
declare(strict_types=1);

require_once __DIR__ . '/cloud-backup.php';

function cloudAdminOverview(PDO $db): array
{
    cloudEnsureTables($db);
    $cfg = cloudConfig();
    $jobs = $db->query("SELECT status, COUNT(*) c FROM cloud_jobs GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $jobCounts = [];
    foreach ($jobs as $r) $jobCounts[(string)$r['status']] = (int)$r['c'];
    $man = $db->query("SELECT status, COUNT(*) c, COALESCE(SUM(size_plain),0) bytes FROM cloud_manifests GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $manCounts = []; $bytes = 0;
    foreach ($man as $r) { $manCounts[(string)$r['status']] = (int)$r['c']; $bytes += (int)$r['bytes']; }
    $lastOk = $db->query("SELECT * FROM cloud_manifests WHERE status='verified' ORDER BY verified_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    $lastFail = $db->query("SELECT * FROM cloud_jobs WHERE status='failed' ORDER BY updated_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    $paths = [];
    foreach (['.madar-admin' => storage(), 'backups' => storage().'/backups', 'academy-backups' => storage().'/academy-backups', 'stories-archive' => storage().'/stories-archive', 'library-media' => realpath(__DIR__.'/../library-media') ?: (dirname(__DIR__).'/library-media'), 'academy-media' => realpath(__DIR__.'/../academy-media') ?: (dirname(__DIR__).'/academy-media')] as $label => $p) {
        $paths[$label] = cloudDirStats($p);
    }
    return [
        'connected' => cloudConnected(),
        'configured' => cloudConfigured(),
        'account_email' => (string)($cfg['account_email'] ?? ''),
        'account_name' => (string)($cfg['account_name'] ?? ''),
        'folder_root' => (string)($cfg['folder_root'] ?? 'Madar Al Huda Cloud Storage'),
        'quota_bytes' => (int)($cfg['quota_bytes'] ?? (50 * 1024 * 1024 * 1024)),
        'jobs' => $jobCounts,
        'manifests' => $manCounts,
        'verified_bytes' => $bytes,
        'last_ok' => $lastOk,
        'last_fail' => $lastFail,
        'paths' => $paths,
        'fingerprint' => is_file(cloudConfigPath('vault.key')) ? cloudKeyFingerprint() : '',
        'has_wrap' => cloudHasPassphraseWrap(),
    ];
}

function cloudDirStats(string $path): array
{
    $out = ['path'=>$path,'exists'=>is_dir($path),'bytes'=>0,'files'=>0];
    if (!is_dir($path)) return $out;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) { $out['files']++; $out['bytes'] += $f->getSize(); }
        if ($out['files'] > 200000) break;
    }
    return $out;
}

function cloudNormalizeClientId(string $value): string
{
    $value = trim($value);
    if ($value === '') return '';
    if (preg_match('/^[A-Za-z0-9\-]+\.apps\.googleusercontent\.com$/D', $value) !== 1) {
        throw new InvalidArgumentException('Client ID غير صالح. الصقه كما هو من Google Cloud (وينتهي بـ apps.googleusercontent.com) ولا تضع البريد الإلكتروني أو رابطًا.');
    }
    return $value;
}

function cloudNormalizeRedirectUri(string $value): string
{
    $value = trim($value);
    if ($value === '') return '';
    $parts = parse_url($value);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = (string)($parts['host'] ?? '');
    $path = (string)($parts['path'] ?? '');
    $query = (string)($parts['query'] ?? '');
    if ($scheme !== 'https' || $host === '' || $path !== '/admin/' || $query !== 'cloud_oauth=callback') {
        throw new InvalidArgumentException('Redirect URI غير صالح. استخدم: https://quran.abdulrahmanalsaeed.com/admin/?cloud_oauth=callback');
    }
    return 'https://' . $host . $path . '?' . $query;
}

function cloudApplyConfigFromPost(): array
{
    $clientId = cloudNormalizeClientId((string)($_POST['client_id'] ?? ''));
    $clientSecret = trim((string)($_POST['client_secret'] ?? ''));
    $redirect = cloudNormalizeRedirectUri((string)($_POST['redirect_uri'] ?? ''));
    $quotaGb = max(1, (float)($_POST['quota_gb'] ?? 50));
    $patch = [
        'quota_bytes' => (int)($quotaGb * 1024 * 1024 * 1024),
        'folder_root' => trim((string)($_POST['folder_root'] ?? 'Madar Al Huda Cloud Storage')) ?: 'Madar Al Huda Cloud Storage',
    ];
    if ($clientId !== '') $patch['client_id'] = $clientId;
    if ($clientSecret !== '') $patch['client_secret'] = $clientSecret;
    if ($redirect !== '') $patch['redirect_uri'] = $redirect;
    return cloudSaveConfig($patch);
}

function cloudHandleAction(PDO $db, string $action, array $user): array
{
    $actor = (string)($user['username'] ?? 'owner');
    switch ($action) {
        case 'cloud_save_config':
            cloudApplyConfigFromPost();
            cloudAudit($db, $actor, 'cloud_save_config', 'config updated');
            return ['ok'=>true,'message'=>'تم حفظ إعدادات السحابة.'];
        case 'cloud_connect':
            // Save + connect in one POST so the user does not have to click twice.
            cloudApplyConfigFromPost();
            if (!cloudConfigured()) throw new InvalidArgumentException('أدخل Client ID و Client Secret ثم اضغط «حفظ وربط Google Drive».');
            $state = cloudB64(random_bytes(18));
            $verifier = cloudB64(random_bytes(48));
            $_SESSION['cloud_oauth_state'] = $state;
            $_SESSION['cloud_oauth_verifier'] = $verifier;
            $_SESSION['cloud_oauth_time'] = time();
            return ['ok'=>true,'redirect'=>cloudOauthStart($state, $verifier)];
        case 'cloud_disconnect':
            cloudDisconnect();
            cloudAudit($db, $actor, 'cloud_disconnect', 'oauth disconnected');
            return ['ok'=>true,'message'=>'تم فصل حساب Google Drive.'];
        case 'cloud_test':
            $about = cloudDriveAbout();
            $email = (string)($about['user']['emailAddress'] ?? '');
            cloudAudit($db, $actor, 'cloud_test', 'about ok '.$email);
            return ['ok'=>true,'message'=>'الاتصال ناجح: '.$email];
        case 'cloud_backup_now':
            $res = cloudBackupDatabase($db, 'manual:'.$actor);
            cloudAudit($db, $actor, 'cloud_backup_now', $res['manifest_id']);
            return ['ok'=>true,'message'=>'تم إنشاء لقطة مشفّرة وجدولتها للرفع: '.$res['manifest_id']];
        case 'cloud_run_worker':
            $done = cloudWorkerTick($db, 1);
            cloudAudit($db, $actor, 'cloud_run_worker', json_encode($done, JSON_UNESCAPED_UNICODE));
            return ['ok'=>true,'message'=>'Worker: '.(empty($done)?'لا توجد مهام جاهزة':json_encode($done, JSON_UNESCAPED_UNICODE))];
        case 'cloud_scan_existing':
            $count = cloudScanExistingBackups($db, $actor);
            return ['ok'=>true,'message'=>'تمت إضافة '.$count.' عنصرًا قديمًا إلى طابور الترحيل (بدون حذف).'];
        case 'cloud_set_wrap':
            $pass = (string)($_POST['recovery_passphrase'] ?? '');
            if ($pass === '') throw new RuntimeException('أدخل عبارة مرور للاستعادة.');
            cloudWrapDek($pass);
            cloudAudit($db, $actor, 'cloud_set_wrap', 'recovery wrap saved');
            return ['ok'=>true,'message'=>'تم حفظ نسخة مفتاح الاستعادة المشفّرة (احتفظ بعبارة المرور خارج السيرفر).'];
        default:
            throw new InvalidArgumentException('إجراء سحابي غير معروف');
    }
}

function cloudScanExistingBackups(PDO $db, string $actor): int
{
    cloudEnsureTables($db);
    $roots = [
        'backup_admin' => storage() . '/backups',
        'backup_academy' => storage() . '/academy-backups',
        'archive_story' => storage() . '/stories-archive',
    ];
    $added = 0;
    foreach ($roots as $kind => $root) {
        if (!is_dir($root)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $path = $f->getPathname();
            $rel = ltrim(str_replace(storage(), '', $path), DIRECTORY_SEPARATOR);
            $sha = null; // lazy: compute at upload time to avoid long scan
            $st = $db->prepare("SELECT id FROM cloud_manifests WHERE source_path=? LIMIT 1");
            $st->execute([$rel]);
            if ($st->fetchColumn()) continue;
            $id = cloudManifestUpsert($db, [
                'kind' => $kind,
                'source_path' => $rel,
                'source_name' => $f->getBasename(),
                'source_mtime' => (int)$f->getMTime(),
                'size_plain' => (int)$f->getSize(),
                'sha256_plain' => '',
                'status' => 'discovered',
                'note' => 'legacy-scan',
                'meta' => ['abs' => $path],
            ]);
            cloudEnqueue($db, 'upload_manifest', ['manifest_id' => $id, 'abs_path' => $path]);
            $added++;
            if ($added >= 500) return $added; // batch
        }
    }
    cloudAudit($db, $actor, 'cloud_scan_existing', 'added='.$added);
    return $added;
}

function cloudHandleOauthCallback(PDO $db): ?string
{
    if (!isset($_GET['cloud_oauth']) || $_GET['cloud_oauth'] !== 'callback') return null;
    $err = trim((string)($_GET['error'] ?? ''));
    if ($err !== '') {
        $desc = trim((string)($_GET['error_description'] ?? $err));
        return 'فشل ربط Google Drive من Google: ' . $desc;
    }
    $state = (string)($_GET['state'] ?? '');
    $code = (string)($_GET['code'] ?? '');
    $expected = (string)($_SESSION['cloud_oauth_state'] ?? '');
    $verifier = (string)($_SESSION['cloud_oauth_verifier'] ?? '');
    $started = (int)($_SESSION['cloud_oauth_time'] ?? 0);
    unset($_SESSION['cloud_oauth_state'], $_SESSION['cloud_oauth_verifier'], $_SESSION['cloud_oauth_time']);
    if ($expected === '' || $verifier === '' || !hash_equals($expected, $state) || $started < time() - 900) {
        return 'فشل ربط Google Drive: حالة OAuth غير صالحة أو منتهية. اضغط «حفظ وربط Google Drive» مرة أخرى.';
    }
    if ($code === '') return 'فشل ربط Google Drive: لم يصل رمز التفويض من Google.';
    try {
        cloudOauthExchange($code, $verifier);
        cloudAudit($db, (string)($_SESSION['user']['username'] ?? 'owner'), 'cloud_oauth_connected', (string)(cloudConfig()['account_email'] ?? ''));
        return 'تم ربط Google Drive بنجاح.';
    } catch (Throwable $e) {
        return 'فشل ربط Google Drive: ' . $e->getMessage();
    }
}
