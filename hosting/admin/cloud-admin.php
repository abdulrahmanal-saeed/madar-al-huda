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
    foreach ($man as $r) { $manCounts[(string)$r['status']] = (int)$r['c']; if ($r['status']==='verified') $bytes += (int)$r['bytes']; }
    $lastOk = $db->query("SELECT * FROM cloud_manifests WHERE status='verified' ORDER BY verified_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    $lastFail = $db->query("SELECT * FROM cloud_jobs WHERE status='failed' ORDER BY updated_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    $paths = [];
    foreach (['.madar-admin' => storage(), 'backups' => storage().'/backups', 'academy-backups' => storage().'/academy-backups', 'stories-archive' => storage().'/stories-archive', 'library-media' => storage().'/library-media', 'academy-media' => storage().'/academy-media', 'academy-catalog-media' => storage().'/academy-catalog-media'] as $label => $p) {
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
        'last_fail' => is_array($lastFail) ? array_merge($lastFail, [
            'last_error' => cloudSafeErrorLabel((string) ($lastFail['last_error'] ?? '')),
        ]) : null,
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
    if ($value !== 'https://quran.abdulrahmanalsaeed.com/admin/?cloud_oauth=callback') {
        throw new InvalidArgumentException('Redirect URI غير صالح. استخدم الرابط المعروض حرفيًا.');
    }
    return $value;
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
            cloudBeginAuthorization($user);
            return ['ok'=>true,'redirect'=>'/admin/?section=cloud&cloud_oauth=authorize'];
        case 'cloud_disconnect':
            unset($_SESSION['cloud_oauth_pending']);
            cloudDisconnect();
            cloudAudit($db, $actor, 'cloud_disconnect', 'oauth disconnected');
            return ['ok'=>true,'message'=>'تم فصل حساب Google Drive.'];
        case 'cloud_test':
            if (!cloudConnected()) throw new InvalidArgumentException('لم يتم ربط Google Drive بعد. أكمل التفويض أولًا.');
            cloudRefreshAccessToken(true);
            $about = cloudDriveAbout();
            $email = (string)($about['user']['emailAddress'] ?? '');
            cloudAudit($db, $actor, 'cloud_test', 'about ok '.$email);
            return ['ok'=>true,'message'=>'الاتصال ناجح: '.$email];
        case 'cloud_backup_now':
            $res = cloudWithWorkerLock(fn()=>cloudBackupDatabase($db, 'manual:'.$actor));
            cloudAudit($db, $actor, 'cloud_backup_now', $res['manifest_id']);
            return ['ok'=>true,'message'=>'تم إنشاء لقطة مشفّرة وجدولتها للرفع: '.$res['manifest_id']];
        case 'cloud_run_worker':
            $done = cloudWorkerTick($db, 1);
            cloudAudit($db, $actor, 'cloud_run_worker', json_encode($done, JSON_UNESCAPED_UNICODE));
            $safeDone = array_map(static function (array $item): array {
                if (isset($item['error'])) $item['error'] = cloudSafeErrorLabel((string) $item['error']);
                return $item;
            }, $done);
            return ['ok'=>true,'message'=>'Worker: '.(empty($safeDone)?'لا توجد مهام جاهزة':json_encode($safeDone, JSON_UNESCAPED_UNICODE))];
        case 'cloud_scan_existing':
            $count = cloudWithWorkerLock(fn()=>cloudScanExistingBackups($db, $actor));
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

/** Discover stable historical files in bounded atomic batches. */
function cloudScanExistingBackups(PDO $db, string $actor, int $limit = 50): int
{
    $account = cloudRequireReady();
    cloudEnsureTables($db);
    $limit = max(1,min(100,$limit));
    $pending = (int)$db->query("SELECT COUNT(*) FROM cloud_jobs WHERE status IN ('queued','retry','running')")->fetchColumn();
    $limit = min($limit,max(0,100-$pending));
    if ($limit === 0) return 0;
    $roots = ['backup_admin'=>'backups','backup_academy'=>'academy-backups','archive_story'=>'stories-archive'];
    $added = 0;
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT id FROM cloud_manifests WHERE source_path=? AND source_mtime=? AND size_plain=? LIMIT 1");
        foreach ($roots as $kind => $dir) {
            $root = storage().'/'.$dir;
            if (!is_dir($root) || is_link($root)) continue;
            $rootNormalized = rtrim(str_replace('\\', '/', $root), '/');
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f->isFile() || $f->isLink()) continue;
                $name = $f->getBasename();
                if (str_starts_with($name,'.') || preg_match('/(?:\.partial|\.tmp|\.lock|-wal|-shm|-journal)$/i',$name)) continue;
                $mtime = $f->getMTime();
                if ($mtime > time()-3600) continue;
                $path = $f->getPathname();
                $pathNormalized = str_replace('\\', '/', $path);
                if (!str_starts_with($pathNormalized, $rootNormalized.'/')) continue;
                $rel = $dir.'/'.substr($pathNormalized, strlen($rootNormalized) + 1);
                try {
                    $expected = cloudMigrationSource($rel);
                    if (rtrim(str_replace('\\', '/', $expected), '/') !== $pathNormalized) continue;
                } catch (InvalidArgumentException) { continue; }
                $size = $f->getSize();
                $st->execute([$rel,$mtime,$size]);
                if ($st->fetchColumn()) continue;
                $id = cloudManifestUpsert($db, [
                    'kind'=>$kind,'source_path'=>$rel,'source_name'=>$name,'source_mtime'=>$mtime,
                    'size_plain'=>$size,'sha256_plain'=>'','status'=>'discovered','protected'=>1,'pinned'=>1,
                    'note'=>'historical-preserve','meta'=>['abs'=>$path,'account_email'=>$account],
                ]);
                cloudEnqueue($db,'upload_manifest',['manifest_id'=>$id,'abs_path'=>$path]);
                if (++$added >= $limit) break 2;
            }
        }
        cloudAudit($db,$actor,'cloud_scan_existing','added='.$added);
        $db->commit();
        return $added;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Bind a single-use OAuth attempt to the signed-in owner and saved configuration. */
function cloudOauthConfigFingerprint(): string
{
    return hash('sha256', json_encode([cloudClientId(), cloudClientSecret(), cloudRedirectUri()], JSON_THROW_ON_ERROR));
}

function cloudBeginAuthorization(array $user): void
{
    if (($user['role'] ?? '') !== 'owner' || (int)($user['id'] ?? 0) <= 0) {
        throw new InvalidArgumentException('ربط السحابة متاح للمالك فقط.');
    }
    if (!cloudConfigured()) throw new InvalidArgumentException('أدخل Client ID و Client Secret أولًا.');
    cloudNormalizeClientId(cloudClientId());
    cloudNormalizeRedirectUri(cloudRedirectUri());
    $_SESSION['cloud_oauth_pending'] = [
        'state' => cloudB64(random_bytes(32)),
        'verifier' => cloudB64(random_bytes(48)),
        'created' => time(),
        'owner' => (int)$user['id'],
        'config' => cloudOauthConfigFingerprint(),
    ];
}

function cloudPendingAuthorization(array $user): array
{
    $pending = $_SESSION['cloud_oauth_pending'] ?? null;
    if (($user['role'] ?? '') !== 'owner' || (int)($user['id'] ?? 0) <= 0 ||
        !is_array($pending) || ($pending['owner'] ?? 0) !== (int)$user['id'] ||
        !is_string($pending['state'] ?? null) || !is_string($pending['verifier'] ?? null) ||
        (int)($pending['created'] ?? 0) < time() - 900 ||
        !hash_equals((string)($pending['config'] ?? ''), cloudOauthConfigFingerprint())) {
        throw new InvalidArgumentException('جلسة تفويض Google غير صالحة أو منتهية. اضغط «حفظ وربط Google Drive» من جديد.');
    }
    return $pending;
}

function cloudPendingAuthorizationUrl(array $user): string
{
    $pending = cloudPendingAuthorization($user);
    return cloudOauthStart($pending['state'], $pending['verifier']);
}

/** Never expose or log OAuth tokens, authorization URLs, request bodies or raw upstream errors. */
function cloudOauthDiagnostic(string $stage, Throwable $failure): string
{
    if ($failure instanceof InvalidArgumentException) return cloudSafeErrorLabel($failure->getMessage());
    $message = $failure->getMessage();
    $safe = match ($message) {
        'The cloud storage folder is unavailable' => 'مجلد إعدادات السحابة غير متاح.',
        'Cloud config could not be encoded' => 'تعذّر ترميز إعدادات السحابة.',
        'Cloud config could not be written', 'Cloud config could not be stored' => 'تعذّر كتابة إعدادات السحابة. افحص صلاحيات المجلد والمساحة.',
        'Google Drive is not connected' => 'لم يتم ربط Google Drive بعد.',
        'Google OAuth returned no refresh token' => 'لم ترسل Google رمز تجديد. أعد التفويض والموافقة.',
        'Google OAuth returned no access token' => 'لم ترسل Google رمز الوصول.',
        'Google Drive account verification failed' => 'تعذّر التحقق من الحساب. تأكد من تفعيل Google Drive API.',
        default => 'تعذّر إتمام الاتصال. راجع سجل PHP باستخدام رمز المرحلة أدناه.',
    };
    if (preg_match('/^Google OAuth (?:exchange|refresh) rejected: (?:invalid_client|invalid_grant|unauthorized_client|invalid_request|invalid_scope|access_denied|server_error|temporarily_unavailable|unknown) HTTP [0-9]{3}$/D', $message) === 1) {
        $safe = $message;
    } elseif (preg_match('/^Google Drive account verification failed HTTP [0-9]{3}$/D', $message) === 1) {
        $safe = $message . ' — تأكد من تفعيل Google Drive API.';
    } elseif (str_starts_with($message, 'HTTP request failed:') || $message === 'HTTP client could not be initialized') {
        $safe = 'تعذّر الاتصال بخوادم Google من الاستضافة. افحص cURL والشبكة.';
    }
    $code = 'OAUTH_' . strtoupper($stage);
    error_log('Madar cloud ' . $code . ': ' . get_class($failure) . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine() . ' — ' . $safe);
    return $safe . ' [' . $code . ']';
}

function cloudHandleOauthCallback(PDO $db, array $user): ?string
{
    if (($_GET['cloud_oauth'] ?? '') !== 'callback') return null;
    try {
        $pending = cloudPendingAuthorization($user);
        $state = $_GET['state'] ?? '';
        if (!is_string($state) || !hash_equals($pending['state'], $state)) {
            return 'فشل ربط Google Drive: حالة OAuth غير صالحة. أعد المحاولة.';
        }
        // Consume only an authenticated, matching attempt; no replay on failure.
        unset($_SESSION['cloud_oauth_pending']);
        $err = $_GET['error'] ?? '';
        if (is_string($err) && $err !== '') {
            return 'لم يكتمل تفويض Google: ' . cloudOauthErrorCode($err);
        }
        $code = $_GET['code'] ?? '';
        if (!is_string($code) || $code === '') return 'لم يصل رمز التفويض من Google. أعد المحاولة.';
        cloudOauthExchange($code, $pending['verifier']);
        cloudAudit($db, (string)$user['id'], 'cloud_oauth_connected', 'account verified');
        return 'تم ربط Google Drive بنجاح والتحقق من الحساب.';
    } catch (Throwable $failure) {
        return cloudOauthDiagnostic('CALLBACK', $failure);
    }
}
