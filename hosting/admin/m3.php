<?php
declare(strict_types=1);

/*
 * M3 — signed remote configuration, release control and private Flutter preview.
 *
 * Local, additive and disabled by default (MADAR_M3=1). It reuses the M1
 * protected boot/audit layer and M2 design tokens/assets. No private signing
 * key is ever stored in SQLite or returned to a browser; publishing reads an
 * operator-supplied key path outside the web root. Everything here only
 * writes DRAFT or staged rows until the owner explicitly activates a signed
 * release.
 */

require_once __DIR__ . '/m2.php';
require_once __DIR__ . '/m3-delta.php';
require_once __DIR__ . '/campaigns.php';
require_once __DIR__ . '/screens.php';
require_once __DIR__ . '/design-style.php';
require_once __DIR__ . '/season-looks.php';

const M3_SCHEMA_VERSION = 1;
/** Schema 2 (M5) adds campaigns. It is signed only when there is something in it, always together with a schema 1 release for older builds. */
const M3_SCHEMA_LATEST = 3;
/** What schema 2 adds; builds of schema 1 are given the same release without them. */
const M3_NEWER_KEYS = ['campaigns', 'layouts', 'navigation', 'style', 'words'];
/** What schema 3 (M7) adds: the launcher icon and the widget look of a campaign. Signed only when a campaign has one, with a schema 2 and a schema 1 release. */
const M3_LOOK_KEY = 'looks';
const M3_MAX_PAYLOAD_BYTES = 524288;
const M3_MAX_MANIFEST_BYTES = 32768;
const M3_MAX_KEYS = 16;
/** Releases are never deleted and each approval keeps two: room for years of them. A stop or a rollback is never held back by it. */
const M3_MAX_RELEASES = 4000;
const M3_MAX_RELEASES_LISTED = 200;
const M3_MAX_HOME_SECTIONS = 20;
const M3_MAX_SHORTCUTS = 24;
const M3_MAX_CARDS = 16;
const M3_MAX_MAINTENANCE = 32;
const M3_MAX_SEARCH_IDS = 500;
const M3_PREVIEW_TTL = 900;
const M3_PREVIEW_TAB_CAPABILITY = 'preview-tab-order-v1';
const M3_RELEASE_CHANNELS = ['play', 'dev', 'preview', 'web'];
const M3_RELEASE_PLATFORMS = ['android', 'web'];
const M3_ARCHIVE_CHANNELS = ['play', 'dev', 'preview', 'web'];

function m3Enabled(): bool
{
    return getenv('MADAR_M3') === '1';
}

function m3RequireEnabled(): void
{
    if (!m3Enabled()) {
        throw new InvalidArgumentException('M3 is disabled. Set MADAR_M3=1 after M1 and M2 are enabled.');
    }
}

/**
 * M3 builds on the protected M1 audit/RBAC layer and the M2 draft systems.
 * Enabling only MADAR_M3 must never bypass either one.
 */
function m3RequireProtected(): void
{
    m3RequireEnabled();
    if (!m3Protected()) {
        throw new InvalidArgumentException('M3 requires both M1 (MADAR_M1=1) and M2 (MADAR_M2=1).');
    }
}

function m3Protected(): bool
{
    return function_exists('m2Protected') && m2Protected() && m2Enabled();
}

function m3Tables(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) return;
    $db->exec('CREATE TABLE IF NOT EXISTS m3_signing_keys (
        key_id TEXT PRIMARY KEY,
        algorithm TEXT NOT NULL DEFAULT "RS256",
        public_jwk TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT "active",
        not_before INTEGER,
        not_after INTEGER,
        created_at INTEGER NOT NULL,
        retired_at INTEGER,
        note TEXT NOT NULL DEFAULT ""
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS m3_design_pairs (
        id TEXT PRIMARY KEY,
        name_ar TEXT NOT NULL,
        name_en TEXT NOT NULL,
        light_theme_id TEXT NOT NULL,
        dark_theme_id TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT "draft",
        revision INTEGER NOT NULL DEFAULT 1,
        created_at INTEGER NOT NULL,
        updated_at INTEGER NOT NULL,
        created_by TEXT NOT NULL,
        updated_by TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS m3_drafts (
        id INTEGER PRIMARY KEY,
        revision INTEGER NOT NULL,
        body TEXT NOT NULL,
        updated_at INTEGER NOT NULL,
        updated_by TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS m3_draft_revisions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        draft_id INTEGER NOT NULL,
        revision INTEGER NOT NULL,
        body TEXT NOT NULL,
        actor TEXT NOT NULL,
        at INTEGER NOT NULL,
        reason TEXT NOT NULL DEFAULT "",
        UNIQUE(draft_id, revision)
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS m3_releases (
        sequence INTEGER PRIMARY KEY AUTOINCREMENT,
        generation INTEGER NOT NULL UNIQUE,
        channel TEXT NOT NULL,
        platform TEXT NOT NULL,
        renderer TEXT NOT NULL DEFAULT "flutter",
        schema_version INTEGER NOT NULL,
        min_app_build INTEGER NOT NULL DEFAULT 0,
        max_app_build INTEGER,
        key_id TEXT NOT NULL,
        manifest_json TEXT NOT NULL,
        payload_json TEXT NOT NULL,
        payload_sha256 TEXT NOT NULL,
        manifest_sha256 TEXT NOT NULL,
        signature TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT "staged",
        created_at INTEGER NOT NULL,
        created_by TEXT NOT NULL,
        activated_at INTEGER,
        superseded_at INTEGER,
        reason TEXT NOT NULL DEFAULT "",
        based_on_generation INTEGER
    )');
    // M5-05: the schema 2 release names the schema 1 release it was signed with.
    if (!in_array('twin_of', array_column($db->query('PRAGMA table_info(m3_releases)')->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) $db->exec('ALTER TABLE m3_releases ADD COLUMN twin_of INTEGER');
    $db->exec('CREATE INDEX IF NOT EXISTS m3_releases_lookup ON m3_releases(channel, platform, renderer, status, generation)');
    $db->exec('CREATE TABLE IF NOT EXISTS m3_preview_tokens (
        token_hash TEXT PRIMARY KEY,
        actor TEXT NOT NULL,
        draft_revision INTEGER NOT NULL,
        created_at INTEGER NOT NULL,
        expires_at INTEGER NOT NULL,
        revoked_at INTEGER
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS m3_withdrawn_assets (
        asset_key TEXT PRIMARY KEY,
        withdrawn_at INTEGER NOT NULL,
        withdrawn_by TEXT NOT NULL,
        note TEXT NOT NULL DEFAULT ""
    )');
    $done[$db] = true;
}

function m3Prepare(PDO $db): void
{
    m3RequireProtected();
    m2Prepare($db);
    m3Tables($db);
}

function m3Actor(array $user): string
{
    return 'user:' . (int) ($user['id'] ?? 0);
}

function m3L(string $ar, string $en): string
{
    return function_exists('m2CurrentAdminLang') && m2CurrentAdminLang() === 'en' ? $en : $ar;
}

function m3AssertAllowed(array $user, string $action, string $section = 'm3_release'): void
{
    m3RequireProtected();
    if (function_exists('allowedAction') && !allowedAction($user, $action, $section)) {
        throw new InvalidArgumentException('Not allowed to perform this M3 action.');
    }
}

function m3Event(PDO $db, string $actor, string $action, string $objectType, string $objectId, string $detail = '', string $outcome = 'success', int $revision = 0): void
{
    m3Tables($db);
    m2Event($db, $actor, $action, $objectType, $objectId, $detail, $outcome, $revision);
}

/** Canonical JSON shared with Flutter (sorted object keys, compact, UTF-8). */
function m3CanonicalJson(mixed $value): string
{
    if ($value instanceof stdClass) {
        $properties = get_object_vars($value);
        if ($properties === []) return '{}';
        $value = $properties;
    }
    if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    if (is_float($value)) {
        if (!is_finite($value)) throw new InvalidArgumentException('Non-finite number in canonical JSON.');
        if (floor($value) === $value && abs($value) < 9.0e15) {
            return (string) (int) $value;
        }
        return json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
    if (!is_array($value) && !$value instanceof stdClass) throw new InvalidArgumentException('Unsupported value in canonical JSON.');
    if (array_is_list($value)) {
        $parts = [];
        foreach ($value as $item) $parts[] = m3CanonicalJson($item);
        return '[' . implode(',', $parts) . ']';
    }
    $keys = array_keys($value);
    foreach ($keys as $key) if (!is_string($key)) throw new InvalidArgumentException('Object keys must be strings.');
    sort($keys, SORT_STRING);
    $parts = [];
    foreach ($keys as $key) {
        $parts[] = json_encode($key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            . ':' . m3CanonicalJson($value[$key]);
    }
    return '{' . implode(',', $parts) . '}';
}

function m3Base64UrlEncode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function m3Base64UrlDecode(string $value): string
{
    if (preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) throw new InvalidArgumentException('Invalid base64url.');
    $padded = $value . str_repeat('=', (4 - strlen($value) % 4) % 4);
    $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
    if ($decoded === false) throw new InvalidArgumentException('Invalid base64url.');
    return $decoded;
}

function m3DerLength(int $length): string
{
    if ($length < 0x80) return chr($length);
    $bytes = '';
    for ($n = $length; $n > 0; $n >>= 8) $bytes = chr($n & 0xff) . $bytes;
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function m3DerInteger(string $unsignedBigEndian): string
{
    $value = ltrim($unsignedBigEndian, "\x00");
    if ($value === '') $value = "\x00";
    if ((ord($value[0]) & 0x80) !== 0) $value = "\x00" . $value;
    return "\x02" . m3DerLength(strlen($value)) . $value;
}

/** Build a SubjectPublicKeyInfo PEM from an RSA JWK (n, e), so only the public JWK is stored. */
function m3PublicPemFromJwk(array $jwk): string
{
    if (($jwk['kty'] ?? '') !== 'RSA' || !is_string($jwk['n'] ?? null) || !is_string($jwk['e'] ?? null)) {
        throw new InvalidArgumentException('Only RSA public JWKs are supported.');
    }
    $n = m3Base64UrlDecode($jwk['n']);
    $e = m3Base64UrlDecode($jwk['e']);
    if (strlen($n) < 256) throw new InvalidArgumentException('RSA signing keys must be at least 2048 bits.');
    $rsa = m3DerInteger($n) . m3DerInteger($e);
    $rsaSequence = "\x30" . m3DerLength(strlen($rsa)) . $rsa;
    $algorithm = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $bitString = "\x03" . m3DerLength(strlen($rsaSequence) + 1) . "\x00" . $rsaSequence;
    $spki = "\x30" . m3DerLength(strlen($algorithm . $bitString)) . $algorithm . $bitString;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** @return array{bits:int, public_pem:string, public_jwk:array} */
function m3ParsePublicKey(string $pem): array
{
    if (trim($pem) === '' || str_contains($pem, 'PRIVATE KEY')) {
        throw new InvalidArgumentException('Provide a public key only.');
    }
    $resource = @openssl_pkey_get_public($pem);
    if ($resource === false) throw new InvalidArgumentException('Invalid public key.');
    $details = openssl_pkey_get_details($resource);
    if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA || !isset($details['rsa']['n'], $details['rsa']['e'])) {
        throw new InvalidArgumentException('Only RSA public keys are supported.');
    }
    $bits = (int) ($details['bits'] ?? 0);
    if ($bits < 2048 || $bits > 4096) throw new InvalidArgumentException('RSA signing keys must be 2048-4096 bits.');
    $jwk = [
        'kty' => 'RSA',
        'n' => m3Base64UrlEncode((string) $details['rsa']['n']),
        'e' => m3Base64UrlEncode((string) $details['rsa']['e']),
        'alg' => 'RS256',
        'use' => 'sig',
    ];
    return ['bits' => $bits, 'public_pem' => (string) $details['key'], 'public_jwk' => $jwk];
}

function m3KeyRow(PDO $db, string $keyId): ?array
{
    m3Tables($db);
    $q = $db->prepare('SELECT * FROM m3_signing_keys WHERE key_id=?');
    $q->execute([$keyId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if ($row === false) return null;
    $jwk = json_decode((string) $row['public_jwk'], true);
    $row['jwk'] = is_array($jwk) ? $jwk : null;
    return $row;
}

/** Register a public verification key. Private key material is rejected. */
function m3RegisterKey(PDO $db, array $user, string $keyId, string $publicPem, string $status = 'active', ?int $notBefore = null, ?int $notAfter = null, string $note = '', ?array $channels = null): array
{
    m3AssertAllowed($user, 'm3_key_register');
    if (preg_match('/^[A-Za-z0-9._-]{3,64}$/D', $keyId) !== 1) throw new InvalidArgumentException('Invalid key id.');
    if (!in_array($status, ['active', 'retired'], true)) throw new InvalidArgumentException('A new key must be active or retired; revoked is set through revocation.');
    if ($notBefore !== null && $notAfter !== null && $notAfter <= $notBefore) throw new InvalidArgumentException('Key validity window is empty.');
    $parsed = m3ParsePublicKey($publicPem);
    $jwk = $parsed['public_jwk'];
    $jwk['kid'] = $keyId;
    if ($channels !== null) {
        $jwk['channels'] = $channels;
        m3KeyChannelsFromJwk($jwk);
        $jwk['channels'] = array_values($channels);
    }
    return locked($db, function () use ($db, $user, $keyId, $jwk, $status, $notBefore, $notAfter, $note): array {
        m3Prepare($db);
        if (m3KeyRow($db, $keyId) !== null) throw new InvalidArgumentException('Key id already exists.');
        $count = (int) $db->query('SELECT COUNT(*) FROM m3_signing_keys')->fetchColumn();
        if ($count >= M3_MAX_KEYS) throw new InvalidArgumentException('Signing key registry is full.');
        $now = time();
        $db->prepare('INSERT INTO m3_signing_keys(key_id, algorithm, public_jwk, status, not_before, not_after, created_at, note)
            VALUES(?,?,?,?,?,?,?,?)')->execute([$keyId, 'RS256', encode($jwk), $status, $notBefore, $notAfter, $now, mb_substr($note, 0, 160)]);
        m3Event($db, m3Actor($user), 'm3.key.register', 'signing_key', $keyId, 'status=' . $status, 'success', 0);
        return m3KeyRow($db, $keyId) ?? throw new RuntimeException('Key was not stored.');
    });
}

function m3KeySetStatus(PDO $db, array $user, string $keyId, string $status): array
{
    m3AssertAllowed($user, 'm3_key_status');
    if (!in_array($status, ['active', 'retired', 'revoked'], true)) throw new InvalidArgumentException('Unknown key status.');
    return locked($db, function () use ($db, $user, $keyId, $status): array {
        m3Prepare($db);
        $row = m3KeyRow($db, $keyId);
        if ($row === null) throw new InvalidArgumentException('Signing key not found.');
        if (($row['status'] ?? '') === 'revoked' && $status !== 'revoked') {
            throw new InvalidArgumentException('A revoked signing key cannot be reinstated.');
        }
        if (($row['status'] ?? '') === $status) return $row;
        $now = time();
        $db->prepare('UPDATE m3_signing_keys SET status=?, retired_at=? WHERE key_id=?')
            ->execute([$status, $status === 'active' ? null : $now, $keyId]);
        m3Event($db, m3Actor($user), 'm3.key.status', 'signing_key', $keyId, 'status=' . $status, 'success', 0);
        return m3KeyRow($db, $keyId) ?? throw new RuntimeException('Key disappeared.');
    });
}

/** Rotate: add a new active public key and retire the previous one in one transaction. */
function m3RotateKey(PDO $db, array $user, string $oldKeyId, string $newKeyId, string $newPublicPem, ?int $notBefore = null, ?int $notAfter = null, ?array $channels = null): array
{
    m3AssertAllowed($user, 'm3_key_rotate');
    if ($oldKeyId === $newKeyId) throw new InvalidArgumentException('Rotation needs a new key id.');
    if (preg_match('/^[A-Za-z0-9._-]{3,64}$/D', $newKeyId) !== 1) throw new InvalidArgumentException('Invalid key id.');
    $parsed = m3ParsePublicKey($newPublicPem);
    $jwk = $parsed['public_jwk'];
    $jwk['kid'] = $newKeyId;
    if ($channels !== null) {
        $jwk['channels'] = $channels;
        m3KeyChannelsFromJwk($jwk);
        $jwk['channels'] = array_values($channels);
    }
    return locked($db, function () use ($db, $user, $oldKeyId, $newKeyId, $jwk, $notBefore, $notAfter): array {
        m3Prepare($db);
        $old = m3KeyRow($db, $oldKeyId);
        if ($old === null) throw new InvalidArgumentException('Old signing key not found.');
        if (($old['status'] ?? '') === 'revoked') throw new InvalidArgumentException('Cannot rotate a revoked key.');
        if (m3KeyRow($db, $newKeyId) !== null) throw new InvalidArgumentException('New key id already exists.');
        $count = (int) $db->query('SELECT COUNT(*) FROM m3_signing_keys')->fetchColumn();
        if ($count >= M3_MAX_KEYS) throw new InvalidArgumentException('Signing key registry is full.');
        $now = time();
        $db->prepare('UPDATE m3_signing_keys SET status="retired", retired_at=? WHERE key_id=?')->execute([$now, $oldKeyId]);
        $db->prepare('INSERT INTO m3_signing_keys(key_id, algorithm, public_jwk, status, not_before, not_after, created_at, note)
            VALUES(?,?,?,?,?,?,?,?)')->execute([$newKeyId, 'RS256', encode($jwk), 'active', $notBefore, $notAfter, $now, 'rotated from ' . $oldKeyId]);
        m3Event($db, m3Actor($user), 'm3.key.rotate', 'signing_key', $newKeyId, 'from=' . $oldKeyId, 'success', 0);
        return ['old' => m3KeyRow($db, $oldKeyId), 'new' => m3KeyRow($db, $newKeyId)];
    });
}

function m3KeyChannelsFromJwk(array $jwk): ?array
{
    if (!array_key_exists('channels', $jwk)) return null;
    $channels = $jwk['channels'];
    if (!is_array($channels) || !array_is_list($channels) || $channels === []) {
        throw new InvalidArgumentException('Invalid public key channel scope.');
    }
    $out = [];
    foreach ($channels as $channel) {
        if (!is_string($channel) || !in_array($channel, M3_RELEASE_CHANNELS, true) || in_array($channel, $out, true)) {
            throw new InvalidArgumentException('Invalid public key channel scope.');
        }
        $out[] = $channel;
    }
    return $out;
}

function m3KeyAllowsChannel(array $jwk, string $channel): bool
{
    try {
        $channels = m3KeyChannelsFromJwk($jwk);
    } catch (Throwable) {
        return false;
    }
    return $channels === null || in_array($channel, $channels, true);
}

/** @return array{0:bool,1:string} */
function m3KeyEligibility(array $keyRow, string $channel, ?int $signedAt = null, ?int $now = null): array
{
    $now ??= time();
    $status = (string) ($keyRow['status'] ?? '');
    if ($status === 'revoked') return [false, 'key_revoked'];
    if (!in_array($status, ['active', 'retired'], true)) return [false, 'key_status'];
    if ((string) ($keyRow['algorithm'] ?? '') !== 'RS256') return [false, 'key_algorithm'];
    $jwk = $keyRow['jwk'] ?? null;
    if (!is_array($jwk) || ($jwk['kty'] ?? null) !== 'RSA'
        || (($jwk['alg'] ?? 'RS256') !== 'RS256') || (($jwk['use'] ?? 'sig') !== 'sig')) {
        return [false, 'key_material'];
    }
    if (array_key_exists('kid', $jwk) && (!is_string($jwk['kid']) || $jwk['kid'] !== (string) ($keyRow['key_id'] ?? ''))) {
        return [false, 'key_id'];
    }
    $notBefore = $keyRow['not_before'] ?? null;
    $notAfter = $keyRow['not_after'] ?? null;
    if ($notBefore !== null && $now < (int) $notBefore) return [false, 'key_not_yet_valid'];
    if ($notAfter !== null && $now > (int) $notAfter) return [false, 'key_expired'];
    if ($status === 'retired' && ($keyRow['retired_at'] ?? null) !== null
        && $signedAt !== null && $signedAt > (int) $keyRow['retired_at']) {
        return [false, 'key_retired_before_signing'];
    }
    if (!m3KeyAllowsChannel($jwk, $channel)) return [false, 'key_channel'];
    return [true, 'ok'];
}

function m3KeyList(PDO $db): array
{
    m3Tables($db);
    return $db->query('SELECT key_id, algorithm, status, not_before, not_after, created_at, retired_at, note FROM m3_signing_keys ORDER BY created_at, key_id')->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Resolves an operator-supplied private key (never in SQLite) to a registered
 * active public key. Returns [keyId, privatePem] or throws safely.
 */
function m3ResolveSigner(PDO $db): array
{
    $path = getenv('MADAR_M3_SIGNING_KEY');
    if (!is_string($path) || trim($path) === '') throw new InvalidArgumentException('M3 signing key is not configured (MADAR_M3_SIGNING_KEY).');
    if (!is_file($path) || !is_readable($path)) throw new InvalidArgumentException('M3 signing key file is not readable.');
    $pem = @file_get_contents($path);
    if (!is_string($pem) || trim($pem) === '') throw new InvalidArgumentException('M3 signing key file is empty.');
    $private = @openssl_pkey_get_private($pem);
    if ($private === false) throw new InvalidArgumentException('M3 signing key is invalid.');
    $details = openssl_pkey_get_details($private);
    if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA || !isset($details['rsa']['n'], $details['rsa']['e'])) {
        throw new InvalidArgumentException('M3 signing key must be RSA.');
    }
    $n = m3Base64UrlEncode((string) $details['rsa']['n']);
    $e = m3Base64UrlEncode((string) $details['rsa']['e']);
    $preferred = getenv('MADAR_M3_SIGNING_KEY_ID');
    $rows = $db->query('SELECT * FROM m3_signing_keys WHERE status="active" ORDER BY created_at, key_id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        if (is_string($preferred) && $preferred !== '' && $row['key_id'] !== $preferred) continue;
        $jwk = json_decode((string) $row['public_jwk'], true);
        if (!is_array($jwk)) continue;
        if (($jwk['n'] ?? null) === $n && ($jwk['e'] ?? null) === $e) {
            return [(string) $row['key_id'], $pem];
        }
    }
    throw new InvalidArgumentException('The configured private key does not match an active registered public key.');
}

function m3SignBytes(string $canonical, string $privatePem): string
{
    $private = @openssl_pkey_get_private($privatePem);
    if ($private === false) throw new InvalidArgumentException('Invalid signing key.');
    $signature = '';
    if (!openssl_sign($canonical, $signature, $private, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Could not sign configuration manifest.');
    }
    return base64_encode($signature);
}

function m3VerifyBytes(string $canonical, string $signatureBase64, array $jwk): bool
{
    try {
        $pem = m3PublicPemFromJwk($jwk);
        $public = @openssl_pkey_get_public($pem);
        if ($public === false) return false;
        $signature = base64_decode($signatureBase64, true);
        if (!is_string($signature) || $signature === '') return false;
        return openssl_verify($canonical, $signature, $public, OPENSSL_ALGO_SHA256) === 1;
    } catch (Throwable) {
        return false;
    }
}

/* -------------------------------------------------------------------------
 * Feature / route / Home registries (typed, bounded; no executable values)
 * ---------------------------------------------------------------------- */

function m3FeatureKeys(): array
{
    return ['home', 'quran', 'adhkar', 'prayer', 'qibla', 'tasbih', 'radio', 'khatma', 'memorize', 'stats', 'zakat', 'ramadan', 'hadith', 'stories', 'fiqh', 'articles', 'academy', 'journeys', 'library', 'search', 'downloads', 'reminders', 'widgets', 'settings', 'feedback', 'names'];
}

/** Screens a build from Google Play knows only from this number on. A build that meets a screen it does not know refuses the whole release. */
const M3_ROUTES_SINCE = [
    '/worship/prayer-times/month' => 8, '/worship/progress' => 8, '/worship/travel' => 8, '/worship/fajr-alarm' => 8, '/tools' => 8, '/settings/account' => 8,
];

/** The screens in [$payload] that some builds of this release would refuse. Only Google Play is numbered by us: the web and test builds are always the newest. @return list<string> */
function m3RouteBuildProblems(array $payload, string $channel, int $minBuild): array
{
    if ($channel !== 'play') return [];
    $found = [];
    array_walk_recursive($payload, static function (mixed $value) use (&$found, $minBuild): void {
        if (is_string($value) && (M3_ROUTES_SINCE[$value] ?? 0) > $minBuild) $found[$value] = M3_ROUTES_SINCE[$value];
    });
    $out = [];
    foreach ($found as $route => $since) $out[] = m2L("الشاشة \u{2066}{$route}\u{2069} موجودة من نسخة {$since} فقط، والنسخ الأقدم سترفض التصميم كله. اختر شاشة أخرى. ولما تصل نسخة {$since} لكل المستخدمين، أصدر التصميم من صفحة الإصدارات الموقّعة بأقل بناء {$since}.",
        "The screen {$route} exists from build {$since} only, and older builds would refuse the whole design. Choose another screen. When every reader has build {$since}, release the design from the signed releases page with minimum build {$since}.");
    return $out;
}

/** The label of a new screen in a list of screens. */
function m3RouteSinceLabel(string $route): string
{
    $since = M3_ROUTES_SINCE[$route] ?? null;
    return $since === null ? '' : ' label="' . e(m2L("من نسخة {$since}", "from build {$since}")) . '"';
}

function m3RouteRegistry(?PDO $db = null): array
{
    // Keep in lockstep with apps/mobile/lib/core/config/m3_config.dart
    // (m3RouteFeatures) and hosting/tests/m3_route_parity_test.php.
    $routes = [
        '/home' => 'home', '/quran' => 'quran', '/quran/read' => 'quran',
        '/quran/recitations' => 'quran', '/quran/tafsir' => 'quran',
        '/quran/tafsir-journey' => 'journeys',
        '/worship' => 'prayer', '/worship/prayer-times' => 'prayer',
        '/worship/prayer-times/month' => 'prayer', '/worship/progress' => 'stats',
        '/worship/travel' => 'prayer', '/worship/fajr-alarm' => 'prayer', '/tools' => 'home',
        '/worship/qibla' => 'qibla', '/worship/adhkar' => 'adhkar',
        '/worship/adhkar/morning' => 'adhkar', '/worship/adhkar/listen' => 'adhkar',
        '/worship/adhkar/quran-duas' => 'adhkar',
        // Legacy shared links are redirected by the client to the canonical paths above.
        '/adhkar' => 'adhkar', '/adhkar/morning' => 'adhkar', '/adhkar/listen' => 'adhkar',
        '/adhkar/quran-duas' => 'adhkar', '/worship/daily-reading' => 'adhkar',
        '/worship/ramadan' => 'ramadan', '/worship/tasbih' => 'tasbih',
        '/worship/cairo-radio' => 'radio',
        '/academy' => 'academy', '/academy/progress' => 'academy', '/academy/review' => 'academy',
        '/library' => 'library', '/library/hadith' => 'hadith', '/library/fiqh' => 'fiqh',
        '/library/articles' => 'articles', '/library/names' => 'names',
        '/library/lessons' => 'library', '/library/prophet-stories' => 'stories',
        '/journeys' => 'journeys',
        '/settings' => 'settings', '/settings/account' => 'settings', '/settings/reminders' => 'reminders',
        '/settings/downloads' => 'downloads', '/settings/feedback' => 'feedback',
        '/search' => 'search', '/memorize' => 'memorize', '/stats' => 'stats',
        '/zakat' => 'zakat', '/widget-content' => 'widgets',
    ];
    if ($db !== null) {
        try {
            $row = library($db);
            $draft = json_decode((string) ($row['draft'] ?? '[]'), true);
            $sections = is_array($draft) ? currentSections($draft) : defaultSections();
            foreach ($sections as $section) {
                $id = is_array($section) ? (string) ($section['id'] ?? '') : '';
                if (preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $id) === 1) {
                    $routes['/library/s/' . $id] = 'library';
                }
            }
        } catch (Throwable) {
            // A missing library table in an isolated unit test keeps the static registry.
        }
    }
    return $routes;
}

/** Exact routes plus the bounded dynamic route families shipped by GoRouter. */
function m3IsKnownRoute(string $route, array $routes): bool
{
    if (str_contains($route, '..') || str_contains($route, '/./')) return false;
    if (array_key_exists($route, $routes)) return true;
    foreach ([
        '#^/academy/(?:level|quiz|exam)/[A-Za-z0-9._-]{1,64}$#D',
        '#^/academy/track/[A-Za-z0-9._-]{1,32}/[A-Za-z0-9._-]{1,64}$#D',
        '#^/academy/lesson/[A-Za-z0-9._-]{1,64}$#D',
        '#^/worship/adhkar/group/[A-Za-z0-9._-]{1,64}$#D',
        '#^/library/s/[A-Za-z0-9._-]{1,64}$#D',
        '#^/journeys/[A-Za-z0-9._-]{1,64}(?:/(?:plan|session/[A-Za-z0-9._-]{1,64}))?$#D',
    ] as $pattern) {
        if (preg_match($pattern, $route) === 1) return true;
    }
    return false;
}

function m3AllowedIcons(): array
{
    return ['menu_book', 'explore', 'radio', 'school', 'balance', 'people', 'touch_app', 'psychology', 'wb_twilight', 'format_quote', 'auto_stories', 'notifications', 'search', 'insights', 'calculate', 'nightlight', 'book', 'schedule', 'headphones'];
}

function m3AllowedFonts(): array
{
    return ['IBMPlexSansArabic', 'NotoKufiArabic', 'NotoNaskhArabic', 'ReemKufi', 'Amiri', 'AmiriQuran', 'NotoSansArabic'];
}

function m3ArtworkBundledAllowList(): array
{
    return [
        'assets/brand/logo-light.png', 'assets/brand/logo-dark.png',
        'assets/brand/wordmark-light.png', 'assets/brand/wordmark-dark.png',
        'assets/brand/splash-light.png', 'assets/brand/splash-dark.png',
        'assets/brand/splash-ayah-light.png', 'assets/brand/splash-ayah-dark.png',
        'assets/brand/loader-emblem.png', 'assets/brand/loader-orbit.png',
        'assets/brand/ramadan-logo-light.png', 'assets/brand/ramadan-logo-dark.png',
        'assets/brand/eid-logo-light.png', 'assets/brand/eid-logo-dark.png',
        'assets/brand/ramadan-splash-light.png', 'assets/brand/ramadan-splash-dark.png',
        'assets/brand/eid-splash-light.png', 'assets/brand/eid-splash-dark.png',
        'assets/images/kaaba.webp', 'assets/images/location_pin.webp',
    ];
}

function m3DefaultHomeSections(): array
{
    $components = [
        'header', 'update_banner', 'announcement', 'prayer', 'ramadan', 'journeys',
        'quick_access', 'web_banner', 'library_promo', 'dua_of_day', 'featured_card', 'hadith_day',
    ];
    $sections = [];
    foreach ($components as $component) {
        $sections[] = ['id' => $component, 'component' => $component, 'visible' => true, 'title' => ['ar' => '', 'en' => '']];
    }
    return $sections;
}

function m3DuplicatableComponents(): array
{
    return ['quick_access', 'library_promo', 'featured_card', 'hadith_day'];
}

function m3HomeComponents(): array
{
    return ['header', 'update_banner', 'announcement', 'prayer', 'ramadan', 'journeys', 'quick_access', 'web_banner', 'library_promo', 'dua_of_day', 'featured_card', 'hadith_day'];
}

function m3DefaultHomeShortcuts(): array
{
    return [
        ['id' => 'reading', 'label' => ['ar' => 'وردك اليومي', 'en' => 'Daily reading'], 'icon' => 'menu_book', 'route' => '/worship/daily-reading', 'visible' => true],
        ['id' => 'qibla', 'label' => ['ar' => 'القبلة', 'en' => 'Qibla'], 'icon' => 'explore', 'route' => '/worship/qibla', 'visible' => true],
        ['id' => 'radio', 'label' => ['ar' => 'إذاعة القرآن', 'en' => 'Quran radio'], 'icon' => 'radio', 'route' => '/worship/cairo-radio', 'visible' => true],
        ['id' => 'academy', 'label' => ['ar' => 'الأكاديمية', 'en' => 'Academy'], 'icon' => 'school', 'route' => '/academy', 'visible' => true],
        ['id' => 'fiqh', 'label' => ['ar' => 'الفقه', 'en' => 'Fiqh'], 'icon' => 'balance', 'route' => '/library/fiqh', 'visible' => true],
        ['id' => 'tasbih', 'label' => ['ar' => 'المسبحة', 'en' => 'Tasbih'], 'icon' => 'touch_app', 'route' => '/worship/tasbih', 'visible' => true],
        ['id' => 'memorize', 'label' => ['ar' => 'الحفظ', 'en' => 'Memorize'], 'icon' => 'psychology', 'route' => '/memorize', 'visible' => true],
        ['id' => 'morning', 'label' => ['ar' => 'أذكار الصباح', 'en' => 'Morning adhkar'], 'icon' => 'wb_twilight', 'route' => '/adhkar/morning', 'visible' => true],
        ['id' => 'hadith', 'label' => ['ar' => 'الحديث', 'en' => 'Hadith'], 'icon' => 'format_quote', 'route' => '/library/hadith', 'visible' => true],
        ['id' => 'stories', 'label' => ['ar' => 'قصص الأنبياء', 'en' => 'Prophet stories'], 'icon' => 'auto_stories', 'route' => '/library/prophet-stories', 'visible' => true],
        ['id' => 'reminders', 'label' => ['ar' => 'التذكيرات', 'en' => 'Reminders'], 'icon' => 'notifications', 'route' => '/settings/reminders', 'visible' => true],
    ];
}

function m3DefaultDesignTokens(): array
{
    return [
        'baseTextScale' => 100,
        'typography' => [
            'uiFont' => 'IBMPlexSansArabic', 'headingFont' => 'IBMPlexSansArabic',
            'displayFont' => 'ReemKufi', 'quranFont' => 'AmiriQuran', 'readingFont' => 'Amiri',
            'sizes' => ['body' => 100, 'title' => 100, 'label' => 100],
            'weights' => ['body' => 400, 'title' => 600, 'label' => 600],
            'lineHeights' => ['body' => 175, 'title' => 140, 'label' => 140],
        ],
        'radii' => ['card' => 18, 'button' => 14, 'input' => 14, 'sheet' => 26, 'dialog' => 24, 'chip' => 999],
        'spacing' => ['scale' => 100, 'density' => 'standard'],
        'components' => ['cardStyle' => 'outlined', 'buttonStyle' => 'filled', 'alignment' => 'start', 'iconSize' => 24],
        'highContrast' => ['pairId' => null],
    ];
}

function m3DefaultArtwork(): array
{
    return [
        'logoLight' => ['kind' => 'bundled', 'asset' => 'assets/brand/logo-light.png'],
        'logoDark' => ['kind' => 'bundled', 'asset' => 'assets/brand/logo-dark.png'],
        'wordmarkLight' => ['kind' => 'bundled', 'asset' => 'assets/brand/wordmark-light.png'],
        'wordmarkDark' => ['kind' => 'bundled', 'asset' => 'assets/brand/wordmark-dark.png'],
        'splashLight' => ['kind' => 'bundled', 'asset' => 'assets/brand/splash-light.png'],
        'splashDark' => ['kind' => 'bundled', 'asset' => 'assets/brand/splash-dark.png'],
        'ayahLight' => ['kind' => 'bundled', 'asset' => 'assets/brand/splash-ayah-light.png'],
        'ayahDark' => ['kind' => 'bundled', 'asset' => 'assets/brand/splash-ayah-dark.png'],
        'emblem' => ['kind' => 'bundled', 'asset' => 'assets/brand/loader-emblem.png'],
        'orbit' => ['kind' => 'bundled', 'asset' => 'assets/brand/loader-orbit.png'],
    ];
}

function m3DefaultUpdatePolicy(): array
{
    return [
        'playOnly' => true,
        'minSupportedBuild' => 0,
        'recommendedBuild' => 0,
        'mandatoryFrom' => null,
        'expiresAt' => null,
        'offlineGraceHours' => 0,
    ];
}

function m3DefaultHomeTabs(): array
{
    return ['home', 'quran', 'adhkar', 'academy', 'library'];
}

function m3DefaultDraft(): array
{
    return [
        'schemaVersion' => M3_SCHEMA_VERSION,
        'design' => [
            'enabled' => false,
            'pairId' => null,
            'highContrastPairId' => null,
            'tokens' => m3DefaultDesignTokens(),
            'artwork' => m3DefaultArtwork(),
            'splash' => ['durationMs' => 1800, 'skippable' => true, 'transition' => 'fade'],
            'loader' => ['enabled' => false, 'style' => 'orbit'],
        ],
        'home' => [
            'enabled' => false,
            'sections' => m3DefaultHomeSections(),
            'shortcuts' => m3DefaultHomeShortcuts(),
            'cards' => [],
            'tabs' => m3DefaultHomeTabs(),
        ],
        'features' => ['flags' => array_fill_keys(m3FeatureKeys(), true), 'emergencyDisabled' => [], 'maintenance' => []],
        'updatePolicy' => m3DefaultUpdatePolicy(),
        'search' => ['hiddenIds' => [], 'withdrawnIds' => []],
        'rollout' => ['campaign' => 'global', 'percent' => 100],
        'campaigns' => [],
        'layouts' => screensNone(),
        'navigation' => null,
        'style' => null,
        'words' => null,
    ];
}

/* -------------------------------------------------------------------------
 * Strict draft validation (Home editor, design tokens, controls, policy)
 * ---------------------------------------------------------------------- */

function m3IsAssoc(array $value): bool
{
    return $value !== [] && !array_is_list($value);
}

function m3ExactKeys(array $value, array $keys, string $label): void
{
    if (array_is_list($value) && $value !== []) throw new InvalidArgumentException($label . ' must be an object.');
    $actual = array_keys($value);
    $expected = $keys;
    sort($actual, SORT_STRING);
    sort($expected, SORT_STRING);
    if ($actual !== $expected) throw new InvalidArgumentException($label . ' has missing or unknown fields.');
}

function m3Bilingual(mixed $value, int $maxBytes, bool $required, string $label): array
{
    if (!is_array($value) || array_is_list($value)) throw new InvalidArgumentException($label . ' must be a bilingual object.');
    m3ExactKeys($value, ['ar', 'en'], $label);
    $out = [];
    foreach (['ar', 'en'] as $lang) {
        $text = $value[$lang] ?? null;
        if (!is_string($text) || strlen($text) > $maxBytes) throw new InvalidArgumentException($label . ' has an invalid ' . $lang . ' value.');
        $text = trim($text);
        if ($required && $text === '') throw new InvalidArgumentException($label . ' is required in both languages.');
        $out[$lang] = $text;
    }
    return $out;
}

function m3IntIn(mixed $value, int $min, int $max, string $label): int
{
    if (!is_int($value) || $value < $min || $value > $max) throw new InvalidArgumentException($label . ' is out of range.');
    return $value;
}

function m3NullableTimestamp(mixed $value, string $label): ?int
{
    if ($value === null) return null;
    return m3IntIn($value, 1, 4102444800, $label);
}

function m3ValidateArtworkRef(mixed $ref, ?PDO $db, string $label, ?array $withdrawn = null): array
{
    if (!is_array($ref) || array_is_list($ref)) throw new InvalidArgumentException($label . ' must be an artwork reference.');
    $kind = $ref['kind'] ?? null;
    if ($kind === 'bundled') {
        m3ExactKeys($ref, ['kind', 'asset'], $label);
        $asset = $ref['asset'] ?? null;
        if (!is_string($asset) || !in_array($asset, m3ArtworkBundledAllowList(), true)) {
            throw new InvalidArgumentException($label . ' references an unapproved bundled asset.');
        }
        $key = 'bundled:' . $asset;
        if (m3ArtworkAssetWithdrawn($db, $key, $withdrawn)) throw new InvalidArgumentException($label . ' references a withdrawn asset.');
        return ['kind' => 'bundled', 'asset' => $asset];
    }
    if ($kind === 'https') {
        m3ExactKeys($ref, ['kind', 'url', 'sha256'], $label);
        $url = $ref['url'] ?? null;
        $sha = $ref['sha256'] ?? null;
        if (!is_string($url) || strlen($url) > 512 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) throw new InvalidArgumentException($label . ' has an invalid URL.');
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || strtolower((string) ($parts['host'] ?? '')) !== 'quran.abdulrahmanalsaeed.com'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException($label . ' must use the approved HTTPS host.');
        }
        $path = (string) ($parts['path'] ?? '');
        if (!preg_match('#^/(madar-web|uploads/m3)/[A-Za-z0-9._/-]+\.(?:png|webp|jpe?g)$#D', $path) || str_contains($path, '..')) {
            throw new InvalidArgumentException($label . ' path is not approved for artwork.');
        }
        if (!is_string($sha) || preg_match('/^[0-9a-f]{64}$/D', $sha) !== 1) throw new InvalidArgumentException($label . ' needs a SHA-256 digest.');
        if (m3ArtworkAssetWithdrawn($db, 'url:' . $url, $withdrawn) || m3ArtworkAssetWithdrawn($db, 'sha:' . $sha, $withdrawn)) {
            throw new InvalidArgumentException($label . ' references a withdrawn asset.');
        }
        return ['kind' => 'https', 'url' => $url, 'sha256' => $sha];
    }
    throw new InvalidArgumentException($label . ' has an unsupported artwork kind.');
}

function m3ValidateArtwork(mixed $artwork, ?PDO $db, ?array $withdrawn = null): array
{
    if (!is_array($artwork)) throw new InvalidArgumentException('Artwork must be an object.');
    $slots = ['logoLight', 'logoDark', 'wordmarkLight', 'wordmarkDark', 'splashLight', 'splashDark', 'ayahLight', 'ayahDark', 'emblem', 'orbit'];
    m3ExactKeys($artwork, $slots, 'Artwork');
    $out = [];
    foreach ($slots as $slot) $out[$slot] = m3ValidateArtworkRef($artwork[$slot], $db, 'Artwork ' . $slot, $withdrawn);
    return $out;
}

function m3ValidateDesignTokens(mixed $tokens): array
{
    if (!is_array($tokens)) throw new InvalidArgumentException('Design tokens must be an object.');
    m3ExactKeys($tokens, ['baseTextScale', 'typography', 'radii', 'spacing', 'components', 'highContrast'], 'Design tokens');
    $base = m3IntIn($tokens['baseTextScale'], 90, 125, 'Base text scale');
    $fonts = m3AllowedFonts();
    $typo = $tokens['typography'];
    if (!is_array($typo)) throw new InvalidArgumentException('Typography must be an object.');
    m3ExactKeys($typo, ['uiFont', 'headingFont', 'displayFont', 'quranFont', 'readingFont', 'sizes', 'weights', 'lineHeights'], 'Typography');
    $outTypo = [];
    foreach (['uiFont', 'headingFont', 'displayFont', 'quranFont', 'readingFont'] as $fontKey) {
        $font = $typo[$fontKey] ?? null;
        if (!is_string($font) || !in_array($font, $fonts, true)) throw new InvalidArgumentException('Typography ' . $fontKey . ' is not a bundled font.');
        $outTypo[$fontKey] = $font;
    }
    $sizes = $typo['sizes'];
    if (!is_array($sizes)) throw new InvalidArgumentException('Type sizes must be an object.');
    m3ExactKeys($sizes, ['body', 'title', 'label'], 'Typography sizes');
    $outSizes = [];
    foreach (['body', 'title', 'label'] as $role) $outSizes[$role] = m3IntIn($sizes[$role], 85, 125, 'Type size ' . $role);
    $weights = $typo['weights'];
    if (!is_array($weights)) throw new InvalidArgumentException('Type weights must be an object.');
    m3ExactKeys($weights, ['body', 'title', 'label'], 'Typography weights');
    $outWeights = [];
    foreach (['body', 'title', 'label'] as $role) {
        $weight = $weights[$role] ?? null;
        if (!is_int($weight) || !in_array($weight, [400, 500, 600, 700], true)) throw new InvalidArgumentException('Type weight ' . $role . ' is not a bundled weight.');
        $outWeights[$role] = $weight;
    }
    $heights = $typo['lineHeights'];
    if (!is_array($heights)) throw new InvalidArgumentException('Line heights must be an object.');
    m3ExactKeys($heights, ['body', 'title', 'label'], 'Typography line heights');
    $outHeights = [];
    foreach (['body', 'title', 'label'] as $role) $outHeights[$role] = m3IntIn($heights[$role], 120, 200, 'Line height ' . $role);
    $outTypo['sizes'] = $outSizes;
    $outTypo['weights'] = $outWeights;
    $outTypo['lineHeights'] = $outHeights;

    $radii = $tokens['radii'];
    if (!is_array($radii)) throw new InvalidArgumentException('Radii must be an object.');
    m3ExactKeys($radii, ['card', 'button', 'input', 'sheet', 'dialog', 'chip'], 'Radii');
    $outRadii = [
        'card' => m3IntIn($radii['card'], 0, 32, 'Card radius'),
        'button' => m3IntIn($radii['button'], 0, 28, 'Button radius'),
        'input' => m3IntIn($radii['input'], 0, 28, 'Input radius'),
        'sheet' => m3IntIn($radii['sheet'], 0, 36, 'Sheet radius'),
        'dialog' => m3IntIn($radii['dialog'], 0, 36, 'Dialog radius'),
        'chip' => m3IntIn($radii['chip'], 0, 999, 'Chip radius'),
    ];
    $spacing = $tokens['spacing'];
    if (!is_array($spacing)) throw new InvalidArgumentException('Spacing must be an object.');
    m3ExactKeys($spacing, ['scale', 'density'], 'Spacing');
    $density = $spacing['density'] ?? null;
    if (!in_array($density, ['compact', 'standard', 'comfortable'], true)) throw new InvalidArgumentException('Unknown spacing density.');
    $outSpacing = ['scale' => m3IntIn($spacing['scale'], 85, 115, 'Spacing scale'), 'density' => $density];
    $components = $tokens['components'];
    if (!is_array($components)) throw new InvalidArgumentException('Component tokens must be an object.');
    m3ExactKeys($components, ['cardStyle', 'buttonStyle', 'alignment', 'iconSize'], 'Component tokens');
    if (!in_array($components['cardStyle'], ['outlined', 'filled', 'elevated'], true)) throw new InvalidArgumentException('Unknown card style.');
    if (!in_array($components['buttonStyle'], ['filled', 'tonal', 'outlined'], true)) throw new InvalidArgumentException('Unknown button style.');
    if (!in_array($components['alignment'], ['start', 'center'], true)) throw new InvalidArgumentException('Unknown content alignment.');
    $outComponents = [
        'cardStyle' => $components['cardStyle'], 'buttonStyle' => $components['buttonStyle'],
        'alignment' => $components['alignment'], 'iconSize' => m3IntIn($components['iconSize'], 20, 28, 'Icon size'),
    ];
    $high = $tokens['highContrast'];
    if (!is_array($high)) throw new InvalidArgumentException('High contrast tokens must be an object.');
    m3ExactKeys($high, ['pairId'], 'High contrast');
    $hcPair = $high['pairId'];
    if ($hcPair !== null && (!is_string($hcPair) || preg_match('/^[A-Za-z0-9._-]{3,64}$/D', $hcPair) !== 1)) throw new InvalidArgumentException('Invalid high contrast pair id.');
    return [
        'baseTextScale' => $base, 'typography' => $outTypo, 'radii' => $outRadii,
        'spacing' => $outSpacing, 'components' => $outComponents, 'highContrast' => ['pairId' => $hcPair],
    ];
}

function m3ValidateDesign(mixed $design, ?PDO $db, ?array $withdrawn = null): array
{
    if (!is_array($design)) throw new InvalidArgumentException('Design must be an object.');
    m3ExactKeys($design, ['enabled', 'pairId', 'highContrastPairId', 'tokens', 'artwork', 'splash', 'loader'], 'Design');
    if (!is_bool($design['enabled'])) throw new InvalidArgumentException('Design.enabled must be boolean.');
    $pairId = $design['pairId'];
    if ($pairId !== null && (!is_string($pairId) || preg_match('/^[A-Za-z0-9._-]{3,64}$/D', $pairId) !== 1)) throw new InvalidArgumentException('Invalid design pair id.');
    if ($pairId !== null && $design['enabled'] !== true) throw new InvalidArgumentException('A selected design pair requires design.enabled=true.');
    $hcPair = $design['highContrastPairId'];
    if ($hcPair !== null && (!is_string($hcPair) || preg_match('/^[A-Za-z0-9._-]{3,64}$/D', $hcPair) !== 1)) throw new InvalidArgumentException('Invalid high contrast pair id.');
    $tokens = m3ValidateDesignTokens($design['tokens']);
    if ($tokens['highContrast']['pairId'] !== null && $hcPair !== null && $tokens['highContrast']['pairId'] !== $hcPair) {
        throw new InvalidArgumentException('High contrast pair ids disagree.');
    }
    $artwork = m3ValidateArtwork($design['artwork'], $db, $withdrawn);
    $splash = $design['splash'];
    if (!is_array($splash)) throw new InvalidArgumentException('Splash must be an object.');
    m3ExactKeys($splash, ['durationMs', 'skippable', 'transition'], 'Splash');
    if (!in_array($splash['transition'], ['none', 'fade'], true)) throw new InvalidArgumentException('Unknown splash transition.');
    if ($splash['skippable'] !== true) throw new InvalidArgumentException('Flutter splash must always be skippable.');
    $outSplash = ['durationMs' => m3IntIn($splash['durationMs'], 0, 1800, 'Splash duration'), 'skippable' => true, 'transition' => $splash['transition']];
    $loader = $design['loader'];
    if (!is_array($loader)) throw new InvalidArgumentException('Loader must be an object.');
    m3ExactKeys($loader, ['enabled', 'style'], 'Loader');
    if (!is_bool($loader['enabled']) || !in_array($loader['style'], ['orbit', 'static'], true)) throw new InvalidArgumentException('Invalid loader tokens.');
    $outLoader = ['enabled' => $loader['enabled'], 'style' => $loader['style']];
    if ($db !== null) {
        foreach (array_filter([$pairId, $hcPair, $tokens['highContrast']['pairId']]) as $id) {
            $row = m3PairRow($db, (string) $id);
            if ($row === null || $row['status'] === 'deleted') throw new InvalidArgumentException('Design pair not found: ' . $id);
        }
    }
    return [
        'enabled' => $design['enabled'], 'pairId' => $pairId, 'highContrastPairId' => $hcPair,
        'tokens' => $tokens, 'artwork' => $artwork, 'splash' => $outSplash, 'loader' => $outLoader,
    ];
}

/** The ordered sections of Home for builds that read schema 1; newer ones may be given a layout (screens.php). */
function m3ValidateHomeSections(mixed $sectionsIn): array
{
    if (!is_array($sectionsIn) || !array_is_list($sectionsIn) || count($sectionsIn) < 1 || count($sectionsIn) > M3_MAX_HOME_SECTIONS) {
        throw new InvalidArgumentException('Home sections must be a bounded non-empty list.');
    }
    $components = m3HomeComponents();
    $duplicatable = m3DuplicatableComponents();
    $seen = [];
    $counts = array_fill_keys($components, 0);
    $visibleCount = 0;
    $sections = [];
    foreach ($sectionsIn as $index => $section) {
        if (!is_array($section)) throw new InvalidArgumentException('Home section must be an object.');
        m3ExactKeys($section, ['id', 'component', 'visible', 'title'], 'Home section');
        $id = $section['id'] ?? null;
        if (!is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $id) !== 1 || isset($seen[$id])) throw new InvalidArgumentException('Home section id is invalid or duplicated.');
        $seen[$id] = true;
        $component = $section['component'] ?? null;
        if (!is_string($component) || !in_array($component, $components, true)) throw new InvalidArgumentException('Home section uses an unregistered component.');
        $counts[$component]++;
        $limit = in_array($component, $duplicatable, true) ? 2 : 1;
        if ($counts[$component] > $limit) throw new InvalidArgumentException('Home component cannot be repeated more than ' . $limit . ' times: ' . $component);
        if (!is_bool($section['visible'])) throw new InvalidArgumentException('Home section visible must be boolean.');
        if ($section['visible']) $visibleCount++;
        $title = m3Bilingual($section['title'], 160, false, 'Home section title');
        $sections[] = ['id' => $id, 'component' => $component, 'visible' => $section['visible'], 'title' => $title];
    }
    if ($visibleCount < 1) throw new InvalidArgumentException('Home must keep at least one visible section.');
    return $sections;
}

function m3ValidateHome(mixed $home, ?PDO $db, bool $allowPreviewTabs = false, ?array $withdrawn = null): array
{
    if (!is_array($home)) throw new InvalidArgumentException('Home configuration must be an object.');
    m3ExactKeys($home, ['enabled', 'sections', 'shortcuts', 'cards', 'tabs'], 'Home');
    if (!is_bool($home['enabled'])) throw new InvalidArgumentException('Home.enabled must be boolean.');
    $tabs = $home['tabs'];
    $expectedTabs = m3DefaultHomeTabs();
    if (!is_array($tabs) || !array_is_list($tabs) || count($tabs) !== count($expectedTabs)) throw new InvalidArgumentException('Home tabs must list all five bottom destinations.');
    $seenTabs = [];
    foreach ($tabs as $tab) {
        if (!is_string($tab) || !in_array($tab, $expectedTabs, true) || isset($seenTabs[$tab])) throw new InvalidArgumentException('Home tabs must be a permutation of the registered destinations.');
        $seenTabs[$tab] = true;
    }
    $tabs = array_values($tabs);
    if (!$allowPreviewTabs && $tabs !== $expectedTabs) {
        throw new InvalidArgumentException('Custom Home tab order is preview-only in M3; restore the bundled order before publishing (M5).');
    }
    $sections = m3ValidateHomeSections($home['sections']);

    $routes = m3RouteRegistry($db);
    $icons = m3AllowedIcons();
    $shortcutsIn = $home['shortcuts'];
    if (!is_array($shortcutsIn) || !array_is_list($shortcutsIn) || count($shortcutsIn) > M3_MAX_SHORTCUTS) throw new InvalidArgumentException('Home shortcuts must be a bounded list.');
    $seenShortcut = [];
    $shortcuts = [];
    foreach ($shortcutsIn as $shortcut) {
        if (!is_array($shortcut)) throw new InvalidArgumentException('Home shortcut must be an object.');
        m3ExactKeys($shortcut, ['id', 'label', 'icon', 'route', 'visible'], 'Home shortcut');
        $id = $shortcut['id'] ?? null;
        if (!is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $id) !== 1 || isset($seenShortcut[$id])) throw new InvalidArgumentException('Home shortcut id is invalid or duplicated.');
        $seenShortcut[$id] = true;
        $icon = $shortcut['icon'] ?? null;
        if (!is_string($icon) || !in_array($icon, $icons, true)) throw new InvalidArgumentException('Home shortcut icon is not registered.');
        $route = $shortcut['route'] ?? null;
        if (!is_string($route) || !m3IsKnownRoute($route, $routes)) throw new InvalidArgumentException('Home shortcut targets an unavailable destination.');
        if (!is_bool($shortcut['visible'])) throw new InvalidArgumentException('Home shortcut visible must be boolean.');
        $label = m3Bilingual($shortcut['label'], 80, true, 'Home shortcut label');
        $shortcuts[] = ['id' => $id, 'label' => $label, 'icon' => $icon, 'route' => $route, 'visible' => $shortcut['visible']];
    }

    $cardsIn = $home['cards'];
    if (!is_array($cardsIn) || !array_is_list($cardsIn) || count($cardsIn) > M3_MAX_CARDS) throw new InvalidArgumentException('Home cards must be a bounded list.');
    $seenCard = [];
    $cards = [];
    foreach ($cardsIn as $card) {
        if (!is_array($card)) throw new InvalidArgumentException('Home card must be an object.');
        m3ExactKeys($card, ['id', 'slot', 'title', 'body', 'asset', 'route', 'visible', 'expiresAt'], 'Home card');
        $id = $card['id'] ?? null;
        if (!is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $id) !== 1 || isset($seenCard[$id])) throw new InvalidArgumentException('Home card id is invalid or duplicated.');
        $seenCard[$id] = true;
        if (!in_array($card['slot'], ['banner', 'featured'], true)) throw new InvalidArgumentException('Home card slot is not registered.');
        if (!is_bool($card['visible'])) throw new InvalidArgumentException('Home card visible must be boolean.');
        $route = $card['route'] ?? null;
        if (!is_string($route) || !m3IsKnownRoute($route, $routes)) throw new InvalidArgumentException('Home card targets an unavailable destination.');
        $cards[] = [
            'id' => $id, 'slot' => $card['slot'],
            'title' => m3Bilingual($card['title'], 160, true, 'Home card title'),
            'body' => m3Bilingual($card['body'], 480, false, 'Home card body'),
            'asset' => m3ValidateArtworkRef($card['asset'], $db, 'Home card asset', $withdrawn),
            'route' => $route, 'visible' => $card['visible'],
            'expiresAt' => m3NullableTimestamp($card['expiresAt'], 'Home card expiry'),
        ];
    }
    return ['enabled' => $home['enabled'], 'sections' => $sections, 'shortcuts' => $shortcuts, 'cards' => $cards, 'tabs' => array_values($tabs)];
}

function m3ValidateFeatures(mixed $features, ?PDO $db): array
{
    if (!is_array($features)) throw new InvalidArgumentException('Features must be an object.');
    m3ExactKeys($features, ['flags', 'emergencyDisabled', 'maintenance'], 'Features');
    $known = m3FeatureKeys();
    $flags = $features['flags'];
    if ($flags instanceof stdClass) $flags = get_object_vars($flags);
    if (!is_array($flags) || ($flags !== [] && array_is_list($flags))) throw new InvalidArgumentException('Feature flags must be an object.');
    $outFlags = [];
    foreach ($flags as $key => $value) {
        if (!is_string($key) || !in_array($key, $known, true)) throw new InvalidArgumentException('Unknown feature flag: ' . $key);
        if (!is_bool($value)) throw new InvalidArgumentException('Feature flag must be boolean: ' . $key);
        $outFlags[$key] = $value;
    }
    $emergency = $features['emergencyDisabled'];
    if (!is_array($emergency) || !array_is_list($emergency)) throw new InvalidArgumentException('Emergency disabled features must be a list.');
    $seenEmergency = [];
    foreach ($emergency as $key) {
        if (!is_string($key) || !in_array($key, $known, true) || isset($seenEmergency[$key])) throw new InvalidArgumentException('Unknown or repeated emergency feature.');
        $seenEmergency[$key] = true;
    }
    $maintenanceIn = $features['maintenance'];
    if (!is_array($maintenanceIn) || !array_is_list($maintenanceIn) || count($maintenanceIn) > M3_MAX_MAINTENANCE) throw new InvalidArgumentException('Maintenance rules must be a bounded list.');
    $routes = m3RouteRegistry($db);
    $seen = [];
    $maintenance = [];
    foreach ($maintenanceIn as $rule) {
        if (!is_array($rule)) throw new InvalidArgumentException('Maintenance rule must be an object.');
        m3ExactKeys($rule, ['id', 'scope', 'target', 'startAt', 'endAt', 'channels', 'platforms', 'minBuild', 'maxBuild', 'cohortPercent', 'message'], 'Maintenance rule');
        $id = $rule['id'] ?? null;
        if (!is_string($id) || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $id) !== 1 || isset($seen[$id])) throw new InvalidArgumentException('Maintenance id is invalid or duplicated.');
        $seen[$id] = true;
        $scope = $rule['scope'] ?? null;
        $target = $rule['target'] ?? null;
        if ($scope === 'feature') {
            if (!is_string($target) || !in_array($target, $known, true)) throw new InvalidArgumentException('Maintenance targets an unknown feature.');
        } elseif ($scope === 'route') {
            if (!is_string($target) || !m3IsKnownRoute($target, $routes)) throw new InvalidArgumentException('Maintenance targets an unavailable route.');
        } else {
            throw new InvalidArgumentException('Unknown maintenance scope.');
        }
        $start = m3IntIn($rule['startAt'], 0, 4102444800, 'Maintenance start');
        $end = m3IntIn($rule['endAt'], 1, 4102444800, 'Maintenance end');
        if ($end <= $start) throw new InvalidArgumentException('Maintenance window is empty.');
        $channels = $rule['channels'];
        $platforms = $rule['platforms'];
        if (!is_array($channels) || !array_is_list($channels) || $channels === [] || array_diff($channels, M3_ARCHIVE_CHANNELS) !== []) throw new InvalidArgumentException('Maintenance channels are invalid.');
        if (!is_array($platforms) || !array_is_list($platforms) || $platforms === [] || array_diff($platforms, M3_RELEASE_PLATFORMS) !== []) throw new InvalidArgumentException('Maintenance platforms are invalid.');
        $channels = array_values(array_unique($channels));
        $platforms = array_values(array_unique($platforms));
        $min = m3IntIn($rule['minBuild'], 0, 2100000000, 'Maintenance minimum build');
        $max = $rule['maxBuild'];
        if ($max !== null) {
            $max = m3IntIn($max, 0, 2100000000, 'Maintenance maximum build');
            if ($max < $min) throw new InvalidArgumentException('Maintenance build window is empty.');
        }
        $maintenance[] = [
            'id' => $id, 'scope' => $scope, 'target' => $target, 'startAt' => $start, 'endAt' => $end,
            'channels' => $channels, 'platforms' => $platforms, 'minBuild' => $min, 'maxBuild' => $max,
            'cohortPercent' => m3IntIn($rule['cohortPercent'], 0, 100, 'Maintenance cohort'),
            'message' => m3Bilingual($rule['message'], 600, true, 'Maintenance message'),
        ];
    }
    return ['flags' => $outFlags, 'emergencyDisabled' => array_keys($seenEmergency), 'maintenance' => $maintenance];
}

/**
 * Empty PHP arrays are ambiguous after json_decode(..., true). The contract
 * for `features.flags` is always a JSON object, so emit `{}` for an empty map
 * in drafts, signed payloads, feed envelopes and rollback projections.
 * @return array<string,bool>|stdClass
 */
function m3FeatureFlagsForJson(mixed $flags): array|stdClass
{
    if (!is_array($flags)) $flags = [];
    return $flags === [] ? new stdClass() : $flags;
}

function m3ValidateUpdatePolicy(mixed $policy): array
{
    if (!is_array($policy)) throw new InvalidArgumentException('Update policy must be an object.');
    m3ExactKeys($policy, ['playOnly', 'minSupportedBuild', 'recommendedBuild', 'mandatoryFrom', 'expiresAt', 'offlineGraceHours'], 'Update policy');
    if ($policy['playOnly'] !== true) throw new InvalidArgumentException('Updates must remain Play-only.');
    $min = m3IntIn($policy['minSupportedBuild'], 0, 2100000000, 'Minimum supported build');
    $recommended = m3IntIn($policy['recommendedBuild'], 0, 2100000000, 'Recommended build');
    if ($recommended !== 0 && $recommended < $min) throw new InvalidArgumentException('Recommended build cannot be below the minimum supported build.');
    $mandatory = m3NullableTimestamp($policy['mandatoryFrom'], 'Mandatory-from time');
    $expires = m3NullableTimestamp($policy['expiresAt'], 'Policy expiry');
    if ($mandatory !== null && $expires !== null && $expires <= $mandatory) throw new InvalidArgumentException('Update policy expires before it becomes mandatory.');
    return [
        'playOnly' => true, 'minSupportedBuild' => $min, 'recommendedBuild' => $recommended,
        'mandatoryFrom' => $mandatory, 'expiresAt' => $expires,
        'offlineGraceHours' => m3IntIn($policy['offlineGraceHours'], 0, 168, 'Offline grace hours'),
    ];
}

function m3ValidateSearch(mixed $search): array
{
    if (!is_array($search)) throw new InvalidArgumentException('Search gates must be an object.');
    m3ExactKeys($search, ['hiddenIds', 'withdrawnIds'], 'Search gates');
    $out = [];
    foreach (['hiddenIds', 'withdrawnIds'] as $key) {
        $list = $search[$key];
        if (!is_array($list) || !array_is_list($list) || count($list) > M3_MAX_SEARCH_IDS) throw new InvalidArgumentException('Search gate list is invalid: ' . $key);
        $seen = [];
        foreach ($list as $id) {
            if (!is_string($id) || preg_match('/^[A-Za-z0-9._:-]{1,120}$/D', $id) !== 1 || isset($seen[$id])) throw new InvalidArgumentException('Search gate id is invalid or repeated.');
            $seen[$id] = true;
        }
        $out[$key] = array_keys($seen);
    }
    return $out;
}

function m3ValidateRollout(mixed $rollout): array
{
    if (!is_array($rollout)) throw new InvalidArgumentException('Rollout must be an object.');
    m3ExactKeys($rollout, ['campaign', 'percent'], 'Rollout');
    $campaign = $rollout['campaign'] ?? null;
    if (!is_string($campaign) || preg_match('/^[A-Za-z0-9._-]{3,64}$/D', $campaign) !== 1) throw new InvalidArgumentException('Rollout campaign id is invalid.');
    return ['campaign' => $campaign, 'percent' => m3IntIn($rollout['percent'], 0, 100, 'Rollout percent')];
}

function m3ValidateDraft(mixed $draft, ?PDO $db = null, bool $allowPreviewTabs = false): array
{
    if (!is_array($draft)) throw new InvalidArgumentException('M3 draft must be an object.');
    // Drafts saved before M5 have no campaigns, layouts or tabs of their own.
    $draft += ['campaigns' => [], 'layouts' => screensNone(), 'navigation' => null, 'style' => null, 'words' => null];
    m3ExactKeys($draft, ['schemaVersion', 'design', 'home', 'features', 'updatePolicy', 'search', 'rollout', 'campaigns', 'layouts', 'navigation', 'style', 'words'], 'M3 draft');
    if ($draft['schemaVersion'] !== M3_SCHEMA_VERSION) throw new InvalidArgumentException('Unsupported M3 draft schema.');
    $out = [
        'schemaVersion' => M3_SCHEMA_VERSION,
        'design' => m3ValidateDesign($draft['design'], $db),
        'home' => m3ValidateHome($draft['home'], $db, $allowPreviewTabs),
        'features' => m3ValidateFeatures($draft['features'], $db),
        'updatePolicy' => m3ValidateUpdatePolicy($draft['updatePolicy']),
        'search' => m3ValidateSearch($draft['search']),
        'rollout' => m3ValidateRollout($draft['rollout']),
        'campaigns' => campaignsValidate($draft['campaigns'], $db, false),
        'layouts' => screensValidate($draft['layouts'], $db),
        'navigation' => screenNavigation($draft['navigation']),
        'style' => styleValidate($draft['style'], $db),
        'words' => wordsValidate($draft['words']),
    ];
    screensQuota($out['campaigns'], $out['layouts'], $out['style']);
    return $out;
}

/* -------------------------------------------------------------------------
 * Additive draft storage and paired design themes
 * ---------------------------------------------------------------------- */

function m3Draft(PDO $db): array
{
    m3Tables($db);
    $row = $db->query('SELECT * FROM m3_drafts WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    if ($row !== false) {
        $body = json_decode((string) $row['body'], true);
        if (!is_array($body)) throw new RuntimeException('Stored M3 draft is damaged.');
        return ['revision' => (int) $row['revision'], 'body' => $body, 'updated_at' => (int) $row['updated_at'], 'updated_by' => (string) $row['updated_by']];
    }
    $default = m3DefaultDraft();
    $now = time();
    $db->prepare('INSERT INTO m3_drafts(id, revision, body, updated_at, updated_by) VALUES(1, 1, ?, ?, ?)')
        ->execute([encode($default), $now, 'system']);
    $db->prepare('INSERT OR IGNORE INTO m3_draft_revisions(draft_id, revision, body, actor, at, reason) VALUES(1, 1, ?, ?, ?, ?)')
        ->execute([encode($default), 'system', $now, 'bundled default']);
    return ['revision' => 1, 'body' => $default, 'updated_at' => $now, 'updated_by' => 'system'];
}

function m3DraftRevisionBody(PDO $db, int $revision): ?array
{
    m3Tables($db);
    $q = $db->prepare('SELECT body FROM m3_draft_revisions WHERE draft_id=1 AND revision=?');
    $q->execute([$revision]);
    $body = $q->fetchColumn();
    if (!is_string($body)) return null;
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

function m3DraftSaveInTransaction(PDO $db, array $user, array $body, int $expectedRevision, string $reason): array
{
    // Draft storage may retain preview-only tab order for private preview;
    // release/payload validation below still requires the bundled order.
    $valid = m3ValidateDraft($body, $db, true);
    $stored = $valid;
    $stored['features']['flags'] = m3FeatureFlagsForJson($stored['features']['flags']);
    $encoded = encode($stored);
    if (strlen($encoded) > 262144) throw new InvalidArgumentException('M3 draft is too large.');
    $newRevision = $expectedRevision + 1;
    $now = time();
    $actor = m3Actor($user);
    $updated = $db->prepare('UPDATE m3_drafts SET revision=?, body=?, updated_at=?, updated_by=? WHERE id=1 AND revision=?');
    $updated->execute([$newRevision, $encoded, $now, $actor, $expectedRevision]);
    if ($updated->rowCount() !== 1) throw new InvalidArgumentException('M3 draft changed in another session; reload before saving.');
    $db->prepare('INSERT INTO m3_draft_revisions(draft_id, revision, body, actor, at, reason) VALUES(1, ?, ?, ?, ?, ?)')
        ->execute([$newRevision, $encoded, $actor, $now, mb_substr($reason, 0, 200)]);
    m3Event($db, $actor, 'm3.draft.save', 'm3_draft', 'draft:1', 'revision=' . $newRevision, 'success', $newRevision);
    return ['revision' => $newRevision, 'body' => $valid, 'updated_at' => $now, 'updated_by' => $actor];
}

function m3SaveDraft(PDO $db, array $user, array $body, int $expectedRevision, string $reason = ''): array
{
    m3AssertAllowed($user, 'm3_draft_save');
    return locked($db, function () use ($db, $user, $body, $expectedRevision, $reason): array {
        m3Prepare($db);
        $current = m3Draft($db);
        if ($current['revision'] !== $expectedRevision) throw new InvalidArgumentException('M3 draft revision conflict.');
        // A page or a tool that does not know campaigns or layouts must not drop them.
        $body += array_intersect_key($current['body'], array_fill_keys(M3_NEWER_KEYS, 1));
        return m3DraftSaveInTransaction($db, $user, $body, $expectedRevision, $reason);
    });
}

/** Applies an owner mutation to the current draft without any publish/activation side effect. */
function m3MutateDraft(PDO $db, array $user, callable $mutate, string $reason): array
{
    return locked($db, function () use ($db, $user, $mutate, $reason): array {
        m3Prepare($db);
        $current = m3Draft($db);
        $body = $mutate($current['body'], $db);
        if (!is_array($body)) throw new RuntimeException('Draft mutation returned no body.');
        return m3DraftSaveInTransaction($db, $user, $body, $current['revision'], $reason);
    });
}

function m3PairRow(PDO $db, string $id): ?array
{
    m3Tables($db);
    $q = $db->prepare('SELECT * FROM m3_design_pairs WHERE id=?');
    $q->execute([$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function m3PairList(PDO $db): array
{
    m3Tables($db);
    return $db->query('SELECT * FROM m3_design_pairs WHERE status <> "deleted" ORDER BY status="active" DESC, updated_at DESC, id')->fetchAll(PDO::FETCH_ASSOC);
}

/** @return array{light:array, dark:array} validated theme documents */
function m3PairThemeDocuments(PDO $db, string $lightThemeId, string $darkThemeId): array
{
    $light = m2ThemeRow($db, $lightThemeId);
    $dark = m2ThemeRow($db, $darkThemeId);
    if ($light === null || $dark === null) throw new InvalidArgumentException('Both paired themes must exist.');
    if (in_array($light['status'] ?? '', ['deleted', 'archived'], true) || in_array($dark['status'] ?? '', ['deleted', 'archived'], true)) {
        throw new InvalidArgumentException('Archived or deleted themes cannot be paired.');
    }
    if (!is_array($light['body'] ?? null) || !is_array($dark['body'] ?? null)) throw new InvalidArgumentException('A paired theme body is damaged.');
    $lightBody = m2ValidateDesignDocument($light['body']);
    $darkBody = m2ValidateDesignDocument($dark['body']);
    if (!str_ends_with((string) $lightBody['baseProfile'], '-light')) throw new InvalidArgumentException('The light theme must be based on a light profile.');
    if (!str_ends_with((string) $darkBody['baseProfile'], '-dark')) throw new InvalidArgumentException('The dark theme must be based on a dark profile.');
    return ['light' => $lightBody, 'dark' => $darkBody];
}

function m3HighContrastValid(array $theme): bool
{
    $pairs = [
        ['onSurface', 'surface'], ['onSurfaceVariant', 'surface'], ['primary', 'surface'], ['secondary', 'surface'],
        ['onPrimary', 'primary'], ['onSecondary', 'secondary'], ['onTertiary', 'tertiary'],
        ['onPrimaryContainer', 'primaryContainer'], ['onSecondaryContainer', 'secondaryContainer'],
        ['onTertiaryContainer', 'tertiaryContainer'], ['onError', 'error'], ['onErrorContainer', 'errorContainer'],
        ['inversePrimary', 'inverseSurface'], ['heroInk', 'heroStart'], ['heroInk', 'heroEnd'],
    ];
    foreach ($theme['palettes'] ?? [] as $palette) {
        foreach ($pairs as [$a, $b]) {
            if (!isset($palette[$a], $palette[$b]) || contrastRatio($palette[$a], $palette[$b]) < 7.0) return false;
        }
    }
    return true;
}

/** M3 pair payload and the legacy 6x38 projection for older feed readers. */
function m3ResolveDesignPair(PDO $db, array $draft, bool $preview = false): array
{
    $design = $draft['design'];
    $pairId = $design['pairId'];
    if ($pairId === null) {
        m2ThemeEnsureDefaults($db, 'system');
        $lightId = 'compiled-regular-light';
        $darkId = 'compiled-regular-dark';
        $name = ['ar' => 'الافتراضي', 'en' => 'Default'];
        $id = 'compiled-default';
    } else {
        $pair = m3PairRow($db, (string) $pairId);
        if ($pair === null || $pair['status'] === 'deleted') throw new InvalidArgumentException('Design pair not found.');
        $lightId = (string) $pair['light_theme_id'];
        $darkId = (string) $pair['dark_theme_id'];
        $name = ['ar' => (string) $pair['name_ar'], 'en' => (string) $pair['name_en']];
        $id = (string) $pair['id'];
    }
    $themes = m3PairThemeDocuments($db, $lightId, $darkId);
    $profiles = array_keys(m2DesignTokens()['palettes'] ?? []);
    $merged = [];
    foreach ($profiles as $profile) {
        $source = str_ends_with($profile, '-dark') ? $themes['dark'] : $themes['light'];
        if (!isset($source['palettes'][$profile])) throw new InvalidArgumentException('Paired theme is missing profile ' . $profile);
        $merged[$profile] = $source['palettes'][$profile];
    }
    $hc = null;
    $hcPairId = $design['highContrastPairId'] ?? ($design['tokens']['highContrast']['pairId'] ?? null);
    if (is_string($hcPairId) && $hcPairId !== '') {
        $row = m3PairRow($db, $hcPairId);
        if ($row === null || $row['status'] === 'deleted') throw new InvalidArgumentException('High contrast pair not found.');
        $hcThemes = m3PairThemeDocuments($db, (string) $row['light_theme_id'], (string) $row['dark_theme_id']);
        if (!m3HighContrastValid($hcThemes['light']) || !m3HighContrastValid($hcThemes['dark'])) {
            throw new InvalidArgumentException('High contrast pair does not meet the 7:1 contrast floor.');
        }
        $hc = ['id' => (string) $row['id'], 'light' => $hcThemes['light'], 'dark' => $hcThemes['dark']];
    }
    $regular = $merged['regular-light'];
    $radius = (int) $design['tokens']['radii']['card'];
    $textScale = (int) $design['tokens']['baseTextScale'];
    return [
        'id' => $id,
        'name' => $name,
        'light' => $themes['light'],
        'dark' => $themes['dark'],
        'mergedProfiles' => $merged,
        'highContrast' => $hc,
        'legacyAppearance' => [
            'theme' => [
                'primary' => $regular['primary'], 'gold' => $regular['secondary'],
                'background' => $regular['surface'], 'ink' => $regular['onSurface'],
                'radius' => $radius, 'textScale' => $textScale,
            ],
            'palettes' => ['version' => 1, 'profiles' => $merged],
        ],
    ];
}

function m3PairCreate(PDO $db, array $user, string $nameAr, string $nameEn, string $lightThemeId, string $darkThemeId): array
{
    m3AssertAllowed($user, 'm3_pair_create');
    if (trim($nameAr) === '' || trim($nameEn) === '' || strlen($nameAr) > 160 || strlen($nameEn) > 160) {
        throw new InvalidArgumentException('Pair names are required in both languages.');
    }
    return locked($db, function () use ($db, $user, $nameAr, $nameEn, $lightThemeId, $darkThemeId): array {
        m3Prepare($db);
        m3PairThemeDocuments($db, $lightThemeId, $darkThemeId);
        $id = 'pair-' . bin2hex(random_bytes(6));
        $now = time();
        $actor = m3Actor($user);
        $db->prepare('INSERT INTO m3_design_pairs(id, name_ar, name_en, light_theme_id, dark_theme_id, status, revision, created_at, updated_at, created_by, updated_by)
            VALUES(?,?,?,?,?,"draft",1,?,?,?,?)')->execute([$id, trim($nameAr), trim($nameEn), $lightThemeId, $darkThemeId, $now, $now, $actor, $actor]);
        m3Event($db, $actor, 'm3.pair.create', 'design_pair', $id, 'light=' . $lightThemeId . ';dark=' . $darkThemeId, 'success', 1);
        return m3PairRow($db, $id) ?? throw new RuntimeException('Pair was not stored.');
    });
}

function m3PairActivate(PDO $db, array $user, string $pairId): array
{
    m3AssertAllowed($user, 'm3_pair_activate');
    return locked($db, function () use ($db, $user, $pairId): array {
        m3Prepare($db);
        $pair = m3PairRow($db, $pairId);
        if ($pair === null || in_array($pair['status'], ['deleted', 'archived'], true)) throw new InvalidArgumentException('Design pair not found.');
        m3PairThemeDocuments($db, (string) $pair['light_theme_id'], (string) $pair['dark_theme_id']);
        $current = m3Draft($db);
        $body = $current['body'];
        $body['design']['enabled'] = true;
        $body['design']['pairId'] = $pairId;
        $saved = m3DraftSaveInTransaction($db, $user, $body, $current['revision'], 'activate design pair draft');
        $now = time();
        $db->prepare('UPDATE m3_design_pairs SET status="draft", updated_at=? WHERE status="active" AND id<>?')->execute([$now, $pairId]);
        $db->prepare('UPDATE m3_design_pairs SET status="active", updated_at=?, updated_by=? WHERE id=?')->execute([$now, m3Actor($user), $pairId]);
        m3Event($db, m3Actor($user), 'm3.pair.activate', 'design_pair', $pairId, 'revision=' . $saved['revision'], 'success', $saved['revision']);
        return ['pair' => m3PairRow($db, $pairId), 'draft' => $saved];
    });
}

function m3PairDeactivate(PDO $db, array $user): array
{
    m3AssertAllowed($user, 'm3_pair_deactivate');
    return locked($db, function () use ($db, $user): array {
        m3Prepare($db);
        $current = m3Draft($db);
        $body = $current['body'];
        $body['design']['pairId'] = null;
        $body['design']['enabled'] = true;
        $saved = m3DraftSaveInTransaction($db, $user, $body, $current['revision'], 'deactivate named pair draft');
        $now = time();
        $db->prepare('UPDATE m3_design_pairs SET status="draft", updated_at=?, updated_by=? WHERE status="active"')->execute([$now, m3Actor($user)]);
        m3Event($db, m3Actor($user), 'm3.pair.deactivate', 'design_pair', 'active', 'revision=' . $saved['revision'], 'success', $saved['revision']);
        return $saved;
    });
}

function m3AssetWithdrawn(PDO $db, string $key): bool
{
    m3Tables($db);
    $q = $db->prepare('SELECT 1 FROM m3_withdrawn_assets WHERE asset_key=?');
    $q->execute([$key]);
    return $q->fetchColumn() !== false;
}

/** @return array<string,true> */
function m3WithdrawnAssetSet(PDO $db): array
{
    m3Tables($db);
    $keys = $db->query('SELECT asset_key FROM m3_withdrawn_assets')->fetchAll(PDO::FETCH_COLUMN);
    $set = [];
    foreach ($keys as $key) if (is_string($key)) $set[$key] = true;
    return $set;
}

function m3ArtworkAssetWithdrawn(?PDO $db, string $key, ?array $withdrawn = null): bool
{
    if ($db === null) return false;
    return $withdrawn !== null ? isset($withdrawn[$key]) : m3AssetWithdrawn($db, $key);
}

function m3WithdrawAsset(PDO $db, array $user, string $key, string $note = ''): array
{
    m3AssertAllowed($user, 'm3_asset_withdraw');
    if (preg_match('/^(?:bundled|url|sha):.{3,600}$/D', $key) !== 1) throw new InvalidArgumentException('Invalid withdrawn asset key.');
    return locked($db, function () use ($db, $user, $key, $note): array {
        m3Prepare($db);
        $db->prepare('INSERT OR IGNORE INTO m3_withdrawn_assets(asset_key, withdrawn_at, withdrawn_by, note) VALUES(?,?,?,?)')
            ->execute([$key, time(), m3Actor($user), mb_substr($note, 0, 200)]);
        m3Event($db, m3Actor($user), 'm3.asset.withdraw', 'artwork', mb_substr($key, 0, 120), 'withdrawn', 'success', 0);
        return ['assetKey' => $key];
    });
}

/* -------------------------------------------------------------------------
 * Signed release construction, activation, rollback, public feed
 * ---------------------------------------------------------------------- */

function m3RequiredCapabilities(int $schema = M3_SCHEMA_VERSION): array
{
    return [...($schema >= 3 ? ['config-v3', 'season-looks-v1'] : []), ...($schema >= 2 ? ['config-v2', 'campaigns-v1', 'layouts-v1', 'navigation-v1', 'style-v1', 'words-v1'] : []), 'config-v1', 'theme-pair-v1', 'home-layout-v1', 'feature-flags-v1', 'maintenance-v1', 'update-policy-v1', 'search-gates-v1', 'rollout-v1', 'preview-isolation-v1', 'brand-artwork-v1', 'renderer-flutter-v1'];
}

/** Builds the bounded data payload from validated draft fields; never contains code or secrets. */
function m3BuildPayload(PDO $db, array $draft, int $generation, bool $preview = false, int $schema = M3_SCHEMA_VERSION): array
{
    $valid = m3ValidateDraft($draft, $db, $preview);
    $pair = m3ResolveDesignPair($db, $valid, $preview);
    return [
        'schemaVersion' => $schema,
        'kind' => 'madar-config',
        'generation' => $generation,
        'preview' => $preview,
        'design' => [
            'enabled' => $valid['design']['enabled'],
            'pairId' => $pair['id'],
            'name' => $pair['name'],
            'light' => $pair['light'],
            'dark' => $pair['dark'],
            'mergedProfiles' => $pair['mergedProfiles'],
            'highContrast' => $pair['highContrast'],
            'legacyAppearance' => $pair['legacyAppearance'],
            'tokens' => $valid['design']['tokens'],
            'artwork' => $valid['design']['artwork'],
            'splash' => $valid['design']['splash'],
            'loader' => $valid['design']['loader'],
        ],
        // Older config readers can consume the same legacy appearance projection.
        'appearance' => $pair['legacyAppearance'],
        'home' => $valid['home'],
        'features' => [
            'flags' => m3FeatureFlagsForJson($valid['features']['flags']),
            'emergencyDisabled' => $valid['features']['emergencyDisabled'],
            'maintenance' => $valid['features']['maintenance'],
        ],
        'updatePolicy' => $valid['updatePolicy'],
        'search' => $valid['search'],
        'rollout' => $valid['rollout'],
    ] + ($schema >= 2 ? ['campaigns' => campaignsForRelease($db, $valid['campaigns']), 'layouts' => $valid['layouts'], 'navigation' => $valid['navigation'], 'style' => $valid['style'], 'words' => $valid['words']] : [])
        + ($schema >= 3 ? [M3_LOOK_KEY => looksOf($db, m3DraftLive($valid))] : []);
}

/** The campaigns of a draft that a release would carry. @return list<string> */
function m3DraftLive(array $draft): array
{
    return array_column(array_filter($draft['campaigns'] ?? [], static fn (array $c): bool => ($c['enabled'] ?? false) === true), 'id');
}

/** Does this draft hold anything that only a newer schema can carry? */
function m3DraftSchema(array $draft, ?PDO $db = null): int
{
    return m3PayloadSchema([M3_LOOK_KEY => $db === null ? [] : looksOf($db, m3DraftLive($draft))] + ['campaigns' => m3DraftLive($draft)] + $draft);
}

/** The schema a release needs: a newer one only when there is something in it that older builds cannot read. */
function m3PayloadSchema(array $newer): int
{
    if (($newer[M3_LOOK_KEY] ?? []) !== []) return 3;
    foreach (M3_NEWER_KEYS as $key) if (is_array($newer[$key] ?? null) && array_filter($newer[$key]) !== []) return 2;
    return M3_SCHEMA_VERSION;
}

/** The same release for builds that read only [$schema]: everything newer left out. */
function m3PayloadForOlder(array $payload, int $schema = M3_SCHEMA_VERSION): array
{
    if ($schema < 3) unset($payload[M3_LOOK_KEY]);
    if ($schema < 2) $payload = array_diff_key($payload, array_fill_keys(M3_NEWER_KEYS, 1));
    return ['schemaVersion' => min($schema, $payload['schemaVersion'])] + $payload;
}

/** Re-validates a stored payload before activation/rollback against current rights and asset rules. */
function m3ValidatePayloadForActivation(PDO $db, mixed $payload, bool $allowPreview = false, ?array $withdrawn = null): array
{
    if (!is_array($payload)) throw new InvalidArgumentException('Payload is not an object.');
    $schema = $payload['schemaVersion'] ?? null;
    $expected = ['schemaVersion', 'kind', 'generation', 'preview', 'design', 'appearance', 'home', 'features', 'updatePolicy', 'search', 'rollout', ...($schema >= 2 ? M3_NEWER_KEYS : []), ...($schema >= 3 ? [M3_LOOK_KEY] : [])];
    m3ExactKeys($payload, $expected, 'Payload');
    if (!is_int($schema) || $schema < M3_SCHEMA_VERSION || $schema > M3_SCHEMA_LATEST || $payload['kind'] !== 'madar-config') throw new InvalidArgumentException('Unsupported payload schema.');
    $generation = m3IntIn($payload['generation'], 0, 2100000000, 'Payload generation');
    if (!$allowPreview && ($generation < 1 || $payload['preview'] !== false)) throw new InvalidArgumentException('Published payload must be non-preview with a positive generation.');
    $design = $payload['design'];
    if (!is_array($design)) throw new InvalidArgumentException('Design payload is damaged.');
    m3ExactKeys($design, ['enabled', 'pairId', 'name', 'light', 'dark', 'mergedProfiles', 'highContrast', 'legacyAppearance', 'tokens', 'artwork', 'splash', 'loader'], 'Design payload');
    if (!is_bool($design['enabled'])) throw new InvalidArgumentException('Design payload enabled is invalid.');
    $light = m2ValidateDesignDocument($design['light']);
    $dark = m2ValidateDesignDocument($design['dark']);
    $profiles = array_keys(m2DesignTokens()['palettes'] ?? []);
    $roles = m2ThemeRoles();
    $roleCount = 0;
    foreach (['light' => $light, 'dark' => $dark] as $side => $doc) {
        if (!str_ends_with((string) $doc['baseProfile'], '-' . $side)) throw new InvalidArgumentException('Paired theme brightness mismatch.');
        if (count($doc['palettes']) !== 6) throw new InvalidArgumentException('Theme must keep six palette profiles.');
        foreach ($doc['palettes'] as $profile => $palette) {
            if (count($palette) !== 38) throw new InvalidArgumentException('Theme must keep 38 colour roles per profile.');
            foreach ($roles as $role) if (!isset($palette[$role])) throw new InvalidArgumentException('Theme palette is incomplete.');
            $roleCount++;
        }
    }
    if ($roleCount !== 12) throw new InvalidArgumentException('Paired themes must carry twelve profile blocks (6 light + 6 dark).');
    $merged = $design['mergedProfiles'];
    if (!is_array($merged) || array_keys($merged) !== $profiles) throw new InvalidArgumentException('Merged palette projection is invalid.');
    foreach ($profiles as $profile) {
        $source = str_ends_with($profile, '-dark') ? $dark : $light;
        if (($merged[$profile] ?? null) !== $source['palettes'][$profile]) throw new InvalidArgumentException('Legacy palette projection does not match the paired themes.');
    }
    $hc = $design['highContrast'];
    if ($hc !== null) {
        if (!is_array($hc)) throw new InvalidArgumentException('High contrast payload is invalid.');
        m3ExactKeys($hc, ['id', 'light', 'dark'], 'High contrast payload');
        $hcLight = m2ValidateDesignDocument($hc['light']);
        $hcDark = m2ValidateDesignDocument($hc['dark']);
        if (!m3HighContrastValid($hcLight) || !m3HighContrastValid($hcDark)) throw new InvalidArgumentException('High contrast pair no longer meets 7:1.');
    }
    $legacy = $payload['appearance'];
    if (!is_array($legacy) || !isset($legacy['theme'], $legacy['palettes'])) throw new InvalidArgumentException('Legacy appearance projection is missing.');
    if (($legacy['palettes']['version'] ?? null) !== 1 || ($legacy['palettes']['profiles'] ?? null) !== $merged) throw new InvalidArgumentException('Legacy appearance palettes do not match.');
    $tokens = m3ValidateDesignTokens($design['tokens']);
    $artwork = m3ValidateArtwork($design['artwork'], $db, $withdrawn);
    $splash = $design['splash'];
    if (!is_array($splash)) throw new InvalidArgumentException('Splash payload is invalid.');
    m3ExactKeys($splash, ['durationMs', 'skippable', 'transition'], 'Splash payload');
    if ($splash['skippable'] !== true || !in_array($splash['transition'], ['none', 'fade'], true)) throw new InvalidArgumentException('Splash payload is unsafe.');
    m3IntIn($splash['durationMs'], 0, 1800, 'Splash duration');
    $loader = $design['loader'];
    if (!is_array($loader)) throw new InvalidArgumentException('Loader payload is invalid.');
    m3ExactKeys($loader, ['enabled', 'style'], 'Loader payload');
    if (!is_bool($loader['enabled']) || !in_array($loader['style'], ['orbit', 'static'], true)) throw new InvalidArgumentException('Loader payload is invalid.');
    $home = m3ValidateHome($payload['home'], $db, $allowPreview, $withdrawn);
    $features = m3ValidateFeatures($payload['features'], $db);
    $policy = m3ValidateUpdatePolicy($payload['updatePolicy']);
    $search = m3ValidateSearch($payload['search']);
    $rollout = m3ValidateRollout($payload['rollout']);
    $campaigns = $schema >= 2 ? campaignsValidate($payload['campaigns'], $db, true, $withdrawn) : [];
    $layouts = $schema >= 2 ? screensValidate($payload['layouts'], $db, $withdrawn) : screensNone();
    $style = $schema >= 2 ? styleValidate($payload['style'], $db, $withdrawn) : null;
    screensQuota($campaigns, $layouts, $style);
    $looks = $schema >= 3 ? looksValidate($payload[M3_LOOK_KEY], array_column($campaigns, 'id')) : [];
    return [
        M3_LOOK_KEY => $looks,
        'campaigns' => $campaigns, 'layouts' => $layouts, 'navigation' => $schema >= 2 ? screenNavigation($payload['navigation']) : null,
        'style' => $style, 'words' => $schema >= 2 ? wordsValidate($payload['words']) : null,
        'generation' => $generation, 'design' => $design, 'tokens' => $tokens, 'artwork' => $artwork,
        'home' => $home, 'features' => $features, 'updatePolicy' => $policy, 'search' => $search, 'rollout' => $rollout,
    ];
}

function m3ReleaseRow(PDO $db, int $generation): ?array
{
    m3Tables($db);
    $q = $db->prepare('SELECT * FROM m3_releases WHERE generation=?');
    $q->execute([$generation]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function m3ReleaseList(PDO $db, int $limit = 50): array
{
    m3Tables($db);
    $limit = max(1, min($limit, M3_MAX_RELEASES_LISTED));
    return $db->query('SELECT generation, channel, platform, renderer, schema_version, min_app_build, max_app_build, key_id, payload_sha256, manifest_sha256, status, created_at, created_by, activated_at, superseded_at, reason, based_on_generation, twin_of FROM m3_releases ORDER BY generation DESC LIMIT ' . $limit)->fetchAll(PDO::FETCH_ASSOC);
}

function m3ReleaseEnvelope(array $row): array
{
    $manifest = json_decode((string) $row['manifest_json'], true);
    $payload = json_decode((string) $row['payload_json'], true);
    if (!is_array($manifest) || !is_array($payload)) throw new RuntimeException('Stored M3 release is damaged.');
    if (isset($payload['features']) && is_array($payload['features'])) {
        $payload['features']['flags'] = m3FeatureFlagsForJson($payload['features']['flags'] ?? []);
    }
    return [
        'version' => 1,
        'manifest' => $manifest,
        'payload' => $payload,
        'signature' => (string) $row['signature'],
    ];
}

/** Inserts a signed release in an existing transaction. No activation occurs here. */
function m3InsertSignedReleaseInTransaction(PDO $db, array $user, array $payload, string $channel, string $platform, int $minBuild, ?int $maxBuild, string $reason, ?int $basedOn, ?int $twinOf = null): array
{
    $schema = (int) $payload['schemaVersion'];
    $generation = (int) $db->query('SELECT COALESCE(MAX(generation), 0) + 1 FROM m3_releases')->fetchColumn();
    if ($generation > 2100000000) throw new RuntimeException('Release generation space exhausted.');
    $payload['generation'] = $generation;
    $payloadCanonical = m3CanonicalJson($payload);
    $payloadJson = encode($payload);
    if (strlen($payloadCanonical) > M3_MAX_PAYLOAD_BYTES || strlen($payloadJson) > M3_MAX_PAYLOAD_BYTES) throw new InvalidArgumentException('Signed configuration payload exceeds the client quota.');
    $payloadHash = hash('sha256', $payloadCanonical);
    [$keyId, $privatePem] = m3ResolveSigner($db);
    $key = m3KeyRow($db, $keyId);
    if ($key === null || $key['status'] !== 'active') throw new InvalidArgumentException('Signing key is not active.');
    $now = time();
    [$keyOk, $keyReason] = m3KeyEligibility($key, $channel, $now, $now);
    if (!$keyOk) throw new InvalidArgumentException('Signing key is not eligible for this release: ' . $keyReason . '.');
    $manifest = [
        'schemaVersion' => $schema, 'kind' => 'madar-config-manifest', 'preview' => false,
        'generation' => $generation, 'channel' => $channel, 'platform' => $platform,
        'renderer' => 'flutter', 'minAppBuild' => $minBuild, 'maxAppBuild' => $maxBuild,
        'requiredCapabilities' => m3RequiredCapabilities($schema), 'payloadSha256' => $payloadHash,
        'issuedAt' => $now, 'expiresAt' => null, 'keyId' => $keyId, 'algorithm' => 'RS256',
    ];
    $manifestJson = m3CanonicalJson($manifest);
    if (strlen($manifestJson) > M3_MAX_MANIFEST_BYTES) throw new InvalidArgumentException('Signed manifest exceeds quota.');
    $signature = m3SignBytes($manifestJson, $privatePem);
    if (!m3VerifyBytes($manifestJson, $signature, $key['jwk'] ?? [])) throw new RuntimeException('Generated signature did not verify.');
    $manifestHash = hash('sha256', $manifestJson);
    $db->prepare('INSERT INTO m3_releases(generation, channel, platform, renderer, schema_version, min_app_build, max_app_build, key_id,
        manifest_json, payload_json, payload_sha256, manifest_sha256, signature, status, created_at, created_by, reason, based_on_generation, twin_of)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,"staged",?,?,?,?,?)')->execute([
        $generation, $channel, $platform, 'flutter', $schema, $minBuild, $maxBuild, $keyId,
        $manifestJson, $payloadJson, $payloadHash, $manifestHash, $signature, $now, m3Actor($user), mb_substr($reason, 0, 240), $basedOn, $twinOf,
    ]);
    m3Event($db, m3Actor($user), 'm3.release.stage', 'm3_release', (string) $generation, 'channel=' . $channel . ';platform=' . $platform . ';sha=' . $payloadHash, 'success', $generation);
    return m3ReleaseRow($db, $generation) ?? throw new RuntimeException('Release was not stored.');
}

/**
 * Signs a payload and, when it holds newer content, its twins for older builds. The older ones are numbered first, so a phone that updates
 * the app always moves forward. They are activated, scheduled, rolled back and revoked as one; it is named by the older number.
 */
function m3StageReleaseInTransaction(PDO $db, array $user, array $payload, string $channel, string $platform, int $minBuild, ?int $maxBuild, string $reason, ?int $basedOn, bool $takesBack = false): array
{
    // Turning M7 off is enough: no release signed after it carries an icon or a widget look.
    if (!opsEnabled()) $payload = m3PayloadForOlder($payload, 2);
    $schema = (int) $payload['schemaVersion'];
    // Stopping and going back carry what readers already have, so they are never held up here.
    if (!$takesBack && ($unknown = m3RouteBuildProblems($payload, $channel, $minBuild)) !== []) throw new InvalidArgumentException(implode(' ', $unknown));
    if (!$takesBack && (int) $db->query('SELECT COUNT(*) FROM m3_releases')->fetchColumn() + $schema > M3_MAX_RELEASES) throw new InvalidArgumentException(m2L('سجل الإصدارات ممتلئ، ولا يمكن اعتماد إصدار جديد. الإيقاف والرجوع يعملان.', 'The release history is full, so nothing new can be approved. Stopping and going back still work.'));
    $row = m3InsertSignedReleaseInTransaction($db, $user, m3PayloadForOlder($payload), $channel, $platform, $minBuild, $maxBuild, $reason, $basedOn);
    for ($for = 2; $for <= $schema; $for++) m3InsertSignedReleaseInTransaction($db, $user, m3PayloadForOlder($payload, $for), $channel, $platform, $minBuild, $maxBuild, $reason, $basedOn === null ? null : (m3ReleaseTwin($db, $basedOn, $for)['generation'] ?? $basedOn), (int) $row['generation']);
    return $row;
}

/** The releases for newer builds that go with [$generation], oldest schema first. @return list<array> */
function m3ReleaseTwins(PDO $db, int $generation): array
{
    $q = $db->prepare('SELECT * FROM m3_releases WHERE twin_of=? ORDER BY generation');
    $q->execute([$generation]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** The newest release that goes with [$generation], or the newest that builds of [$schema] read; null when there is none. */
function m3ReleaseTwin(PDO $db, int $generation, int $schema = M3_SCHEMA_LATEST): ?array
{
    $found = array_filter(m3ReleaseTwins($db, $generation), static fn (array $r): bool => (int) $r['schema_version'] <= $schema);
    return $found === [] ? null : end($found);
}

/** A release and its twins are always handled by the oldest number, whichever of them was named. */
function m3ReleaseLead(PDO $db, int $generation): int
{
    return (int) (m3ReleaseRow($db, $generation)['twin_of'] ?? $generation);
}

function m3CreateRelease(PDO $db, array $user, string $channel, string $platform, int $minBuild = 0, ?int $maxBuild = null, string $reason = ''): array
{
    m3AssertAllowed($user, 'm3_release_create');
    if (!in_array($channel, M3_RELEASE_CHANNELS, true)) throw new InvalidArgumentException('Unknown release channel.');
    if (!in_array($platform, M3_RELEASE_PLATFORMS, true)) throw new InvalidArgumentException('Unknown release platform.');
    m3IntIn($minBuild, 0, 2100000000, 'Minimum application build');
    if ($maxBuild !== null) {
        m3IntIn($maxBuild, 0, 2100000000, 'Maximum application build');
        if ($maxBuild < $minBuild) throw new InvalidArgumentException('Application build window is empty.');
    }
    if (strlen($reason) > 240) throw new InvalidArgumentException('Release reason is too long.');
    return locked($db, function () use ($db, $user, $channel, $platform, $minBuild, $maxBuild, $reason): array {
        m3Prepare($db);
        $draft = m3Draft($db);
        $generation = (int) $db->query('SELECT COALESCE(MAX(generation), 0) + 1 FROM m3_releases')->fetchColumn();
        $payload = m3BuildPayload($db, $draft['body'], $generation, false, m3DraftSchema($draft['body'], $db));
        m3ValidatePayloadForActivation($db, $payload, false);
        $bad = array_merge([], ...array_values(campaignProblems($db, $draft['body']['campaigns'] ?? [], campaignToday())), ...array_map(static fn (?array $blocks): array => screenProblems($db, $blocks), array_values($draft['body']['layouts'] ?? [])));
        if ($bad !== []) throw new InvalidArgumentException(implode(' ', $bad));
        $row = m3StageReleaseInTransaction($db, $user, $payload, $channel, $platform, $minBuild, $maxBuild, $reason, null);
        return ['release' => $row, 'envelope' => m3ReleaseEnvelope($row)];
    });
}

function m3ActivateReleaseInTransaction(PDO $db, array $user, string $generation, string $reason = ''): array
{
    $generation = (string) m3ReleaseLead($db, (int) $generation);
    $row = m3ReleaseRow($db, (int) $generation);
    if ($row === null) throw new InvalidArgumentException('Release not found.');
    $twins = m3ReleaseTwins($db, (int) $generation);
    foreach ([$row, ...$twins] as $one) {
        if ($one['status'] !== 'staged') throw new InvalidArgumentException('Only a staged release can be activated.');
        $payload = json_decode((string) $one['payload_json'], true);
        m3ValidatePayloadForActivation($db, $payload, false);
        $key = m3KeyRow($db, (string) $one['key_id']);
        if ($key === null) throw new InvalidArgumentException('Release signing key is missing.');
        [$keyOk, $keyReason] = m3KeyEligibility($key, (string) $one['channel'], (int) $one['created_at']);
        if (!$keyOk) throw new InvalidArgumentException('Release signing key is revoked or ineligible: ' . $keyReason . '.');
        if (!m3VerifyBytes((string) $one['manifest_json'], (string) $one['signature'], $key['jwk'] ?? [])) throw new InvalidArgumentException('Stored release signature is invalid.');
    }
    $maxPublished = $db->prepare('SELECT COALESCE(MAX(generation), 0) FROM m3_releases WHERE channel=? AND platform=? AND renderer=? AND status<>"revoked" AND generation<>? AND COALESCE(twin_of, 0)<>CAST(? AS INTEGER)');
    $maxPublished->execute([$row['channel'], $row['platform'], $row['renderer'], (int) $generation, (int) $generation]);
    if ((int) $row['generation'] <= (int) $maxPublished->fetchColumn()) throw new InvalidArgumentException('Activation must increase generation for this channel/platform.');
    $alreadyActive = $db->prepare('SELECT 1 FROM m3_releases WHERE channel=? AND platform=? AND renderer=? AND status="published" AND generation=?');
    $alreadyActive->execute([$row['channel'], $row['platform'], $row['renderer'], (int) $generation]);
    if ($alreadyActive->fetchColumn() !== false) throw new InvalidArgumentException('Release is already active.');
    $now = time();
    $db->prepare('UPDATE m3_releases SET status="superseded", superseded_at=? WHERE channel=? AND platform=? AND renderer=? AND status="published"')
        ->execute([$now, $row['channel'], $row['platform'], $row['renderer']]);
    $db->prepare('UPDATE m3_releases SET status="published", activated_at=? WHERE generation=? OR twin_of=?')->execute([$now, (int) $generation, (int) $generation]);
    m3Event($db, m3Actor($user), 'm3.release.activate', 'm3_release', (string) $generation, $reason !== '' ? mb_substr($reason, 0, 240) : 'activated', 'success', (int) $generation);
    $live = m3ReleaseRow($db, (int) $generation) ?? throw new RuntimeException('Release disappeared.');
    m3DeltaBuildInTransaction($db, $live, $now);
    foreach ($twins as $twin) m3DeltaBuildInTransaction($db, m3ReleaseRow($db, (int) $twin['generation']), $now);
    return $live;
}

function m3ActivateRelease(PDO $db, array $user, int $generation, string $reason = ''): array
{
    m3AssertAllowed($user, 'm3_release_activate');
    return locked($db, function () use ($db, $user, $generation, $reason): array {
        m3Prepare($db);
        $row = m3ActivateReleaseInTransaction($db, $user, (string) $generation, $reason);
        return ['release' => $row, 'envelope' => m3ReleaseEnvelope($row)];
    });
}

/**
 * Rollback is a new higher generation carrying the target projection, freshly
 * revalidated and re-signed by the current active key. Withdrawn assets or
 * expired theme rights block the rollback.
 */
function m3RollbackTo(PDO $db, array $user, int $targetGeneration, string $reason = ''): array
{
    m3AssertAllowed($user, 'm3_release_rollback');
    if (strlen($reason) > 240) throw new InvalidArgumentException('Rollback reason is too long.');
    return locked($db, function () use ($db, $user, $targetGeneration, $reason): array {
        m3Prepare($db);
        $targetGeneration = m3ReleaseLead($db, $targetGeneration);
        $target = m3ReleaseRow($db, $targetGeneration);
        if ($target === null || !in_array($target['status'], ['published', 'superseded'], true)) {
            throw new InvalidArgumentException('Rollback target must be a published or superseded release.');
        }
        // The pair comes back whole: the newer payload holds everything of the older one.
        $payload = json_decode((string) (m3ReleaseTwin($db, $targetGeneration) ?? $target)['payload_json'], true);
        if (!is_array($payload)) throw new InvalidArgumentException('Rollback target payload is damaged.');
        unset($payload['generation']);
        $payload['preview'] = false;
        $payload['generation'] = 1;
        if (isset($payload['features']) && is_array($payload['features'])) {
            $payload['features']['flags'] = m3FeatureFlagsForJson($payload['features']['flags'] ?? []);
        }
        // Validate without assigning the real generation first; published
        // rollback keeps the bundled tab order restriction.
        m3ValidatePayloadForActivation($db, $payload, false);
        if (!isset($payload['features']) || !is_array($payload['features'])) throw new InvalidArgumentException('Rollback payload features are damaged.');
        $payload['features']['flags'] = m3FeatureFlagsForJson($payload['features']['flags']);
        $row = m3StageReleaseInTransaction($db, $user, $payload, (string) $target['channel'], (string) $target['platform'],
            (int) $target['min_app_build'], $target['max_app_build'] !== null ? (int) $target['max_app_build'] : null,
            'rollback to ' . $targetGeneration . ($reason !== '' ? ': ' . $reason : ''), $targetGeneration, true);
        $active = m3ActivateReleaseInTransaction($db, $user, (string) $row['generation'], 'rollback to ' . $targetGeneration);
        return ['release' => $active, 'rollbackFromGeneration' => $targetGeneration, 'envelope' => m3ReleaseEnvelope($active)];
    });
}

function m3RevokeRelease(PDO $db, array $user, int $generation, string $reason = ''): array
{
    m3AssertAllowed($user, 'm3_release_revoke');
    return locked($db, function () use ($db, $user, $generation, $reason): array {
        m3Prepare($db);
        $generation = m3ReleaseLead($db, $generation);
        $row = m3ReleaseRow($db, $generation);
        if ($row === null) throw new InvalidArgumentException('Release not found.');
        if ($row['status'] === 'revoked') return $row;
        $now = time();
        $db->prepare('UPDATE m3_releases SET status="revoked", superseded_at=? WHERE generation=? OR twin_of=?')->execute([$now, $generation, $generation]);
        m3Event($db, m3Actor($user), 'm3.release.revoke', 'm3_release', (string) $generation, mb_substr($reason, 0, 240), 'success', $generation);
        return m3ReleaseRow($db, $generation) ?? throw new RuntimeException('Release disappeared.');
    });
}

/**
 * Central delivery eligibility check. A release is served only when its stored
 * metadata, signature and signed payload still verify and its signing key and
 * referenced assets remain eligible at delivery time. Runs before ETag/304.
 *
 * @return array{eligible:bool,reason:string}
 */
function m3ReleaseEligibility(PDO $db, array $row, array $query, ?int $now = null, ?array $withdrawn = null): array
{
    $deny = static fn (string $reason): array => ['eligible' => false, 'reason' => $reason];
    try {
        $now ??= time();
        if (($row['status'] ?? null) !== 'published') return $deny('status');
        $channel = $query['channel'] ?? null;
        $platform = $query['platform'] ?? null;
        $renderer = $query['renderer'] ?? 'flutter';
        $build = $query['build'] ?? null;
        $schema = $query['schema'] ?? M3_SCHEMA_VERSION;
        if (!is_string($channel) || !in_array($channel, M3_RELEASE_CHANNELS, true)
            || !is_string($platform) || !in_array($platform, M3_RELEASE_PLATFORMS, true)
            || $renderer !== 'flutter' || !is_int($build) || $build < 0 || $build > 2100000000
            || !is_int($schema) || $schema < 1 || $schema > 1000) {
            return $deny('query');
        }
        if ((string) ($row['channel'] ?? '') !== $channel
            || (string) ($row['platform'] ?? '') !== $platform
            || (string) ($row['renderer'] ?? '') !== $renderer) {
            return $deny('target');
        }
        $generation = (int) ($row['generation'] ?? 0);
        $schemaVersion = (int) ($row['schema_version'] ?? 0);
        $minBuild = (int) ($row['min_app_build'] ?? -1);
        $maxBuild = ($row['max_app_build'] ?? null) === null ? null : (int) $row['max_app_build'];
        if ($generation < 1 || $schemaVersion < 1 || $schemaVersion > M3_SCHEMA_LATEST || $schemaVersion > $schema
            || $minBuild < 0 || $build < $minBuild || ($maxBuild !== null && $build > $maxBuild)) {
            return $deny('compatibility');
        }
        $rawManifest = (string) ($row['manifest_json'] ?? '');
        if ($rawManifest === '' || strlen($rawManifest) > M3_MAX_MANIFEST_BYTES) return $deny('manifest');
        $manifest = json_decode($rawManifest, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || array_is_list($manifest)) return $deny('manifest');
        m3ExactKeys($manifest, [
            'schemaVersion', 'kind', 'preview', 'generation', 'channel', 'platform', 'renderer',
            'minAppBuild', 'maxAppBuild', 'requiredCapabilities', 'payloadSha256',
            'issuedAt', 'expiresAt', 'keyId', 'algorithm',
        ], 'Manifest');
        if (($row['manifest_sha256'] ?? '') !== hash('sha256', $rawManifest)
            || m3CanonicalJson($manifest) !== $rawManifest) {
            return $deny('manifest_integrity');
        }
        if ($manifest['schemaVersion'] !== $schemaVersion || $manifest['kind'] !== 'madar-config-manifest'
            || $manifest['preview'] !== false || $manifest['renderer'] !== 'flutter'
            || $manifest['algorithm'] !== 'RS256'
            || $manifest['generation'] !== $generation
            || $manifest['channel'] !== $channel || $manifest['platform'] !== $platform
            || $manifest['minAppBuild'] !== $minBuild || $manifest['maxAppBuild'] !== $maxBuild
            || $manifest['keyId'] !== (string) ($row['key_id'] ?? '')
            || $manifest['requiredCapabilities'] !== m3RequiredCapabilities($schemaVersion)) {
            return $deny('manifest_fields');
        }
        $issuedAt = $manifest['issuedAt'];
        $expiresAt = $manifest['expiresAt'];
        if (!is_int($issuedAt) || $issuedAt < 1 || $issuedAt > 4102444800 || $issuedAt > $now + 300
            || ($expiresAt !== null && (!is_int($expiresAt) || $expiresAt < 1 || $expiresAt > 4102444800))) {
            return $deny('manifest_time');
        }
        if ($expiresAt !== null && $now > $expiresAt) return $deny('expired');
        $payloadHash = $manifest['payloadSha256'];
        if (!is_string($payloadHash) || preg_match('/^[0-9a-f]{64}$/D', $payloadHash) !== 1
            || $payloadHash !== (string) ($row['payload_sha256'] ?? '')) {
            return $deny('payload_hash');
        }
        $key = m3KeyRow($db, (string) ($row['key_id'] ?? ''));
        if ($key === null) return $deny('key_missing');
        [$keyOk, $keyReason] = m3KeyEligibility($key, $channel, $issuedAt, $now);
        if (!$keyOk) return $deny($keyReason);
        if (!m3VerifyBytes($rawManifest, (string) ($row['signature'] ?? ''), is_array($key['jwk'] ?? null) ? $key['jwk'] : [])) {
            return $deny('signature');
        }
        $rawPayload = (string) ($row['payload_json'] ?? '');
        if ($rawPayload === '' || strlen($rawPayload) > M3_MAX_PAYLOAD_BYTES) return $deny('payload');
        $payload = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload) || array_is_list($payload) || ($payload['schemaVersion'] ?? null) !== $schemaVersion) return $deny('payload');
        $payloadForHash = $payload;
        if (isset($payloadForHash['features']) && is_array($payloadForHash['features'])) {
            $payloadForHash['features']['flags'] = m3FeatureFlagsForJson($payloadForHash['features']['flags'] ?? []);
        }
        $canonicalPayload = m3CanonicalJson($payloadForHash);
        if (strlen($canonicalPayload) > M3_MAX_PAYLOAD_BYTES
            || hash('sha256', $canonicalPayload) !== $payloadHash) {
            return $deny('payload_integrity');
        }
        $withdrawn ??= m3WithdrawnAssetSet($db);
        $validated = m3ValidatePayloadForActivation($db, $payload, false, $withdrawn);
        if (($validated['generation'] ?? null) !== $generation) return $deny('payload_generation');
        return ['eligible' => true, 'reason' => 'ok'];
    } catch (Throwable) {
        return $deny('invalid');
    }
}

/**
 * Pure feed response for tests and the HTTP wrapper. Only eligible published
 * releases are served; eligibility runs before ETag/304 and on one snapshot.
 */
function m3ConfigResponse(PDO $db, array $query, ?string $ifNoneMatch = null, ?int $now = null): array
{
    $baseHeaders = ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'public, max-age=0, must-revalidate', 'X-Content-Type-Options' => 'nosniff'];
    $notFoundHeaders = $baseHeaders;
    $notFoundHeaders['Cache-Control'] = 'no-store';
    $notFound = ['status' => 404, 'headers' => $notFoundHeaders, 'body' => encode(['error' => 'not_found'])];
    if (!m3Enabled() || !m3Protected()) return $notFound;
    m3Tables($db);
    $channel = $query['channel'] ?? null;
    $platform = $query['platform'] ?? null;
    $renderer = $query['renderer'] ?? 'flutter';
    $build = $query['build'] ?? null;
    $schema = $query['schema'] ?? M3_SCHEMA_VERSION;
    if (!is_string($channel) || !in_array($channel, M3_RELEASE_CHANNELS, true) ||
        !is_string($platform) || !in_array($platform, M3_RELEASE_PLATFORMS, true) ||
        $renderer !== 'flutter' || !is_int($build) || $build < 0 || $build > 2100000000 ||
        !is_int($schema) || $schema < 1 || $schema > 1000) {
        return $notFound;
    }
    $now ??= time();
    $started = false;
    try {
        // Hold one read snapshot from release/key/asset selection through
        // eligibility so a concurrent revocation cannot commit mid-request.
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $started = true;
        }
        // Keep schema comparison numeric without trusting client text.
        $stmt = $db->prepare('SELECT * FROM m3_releases WHERE status="published" AND channel=? AND platform=? AND renderer=? AND schema_version<=?
            AND min_app_build<=? AND (max_app_build IS NULL OR max_app_build>=?) ORDER BY generation DESC LIMIT 1');
        $stmt->execute([$channel, $platform, $renderer, $schema, $build, $build]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            if ($started) $db->commit();
            return $notFound;
        }
        $withdrawn = m3WithdrawnAssetSet($db);
        $eligibility = m3ReleaseEligibility($db, $row, $query, $now, $withdrawn);
        if (!$eligibility['eligible']) {
            if ($started) $db->commit();
            return $notFound;
        }
        $etag = '"m3-' . (int) $row['generation'] . '-' . (string) $row['manifest_sha256'] . '"';
        $headers = $baseHeaders + ['ETag' => $etag];
        if ($ifNoneMatch !== null && trim($ifNoneMatch) === $etag) {
            if ($started) $db->commit();
            return ['status' => 304, 'headers' => $headers, 'body' => ''];
        }
        // A reader that can apply differences names the release it holds. The answer belongs to that base alone, so no cache keeps it.
        $delta = ($query['delta'] ?? null) === true ? m3DeltaFor($db, $row, $query['base'] ?? null, $now) : null;
        if ($delta !== null) {
            if ($started) $db->commit();
            return ['status' => 200, 'headers' => ['Cache-Control' => 'private, no-store'] + $headers, 'body' => $delta, 'generation' => (int) $row['generation'], 'delta' => true];
        }
        $body = encode(m3ReleaseEnvelope($row));
        if ($started) $db->commit();
        return ['status' => 200, 'headers' => $headers, 'body' => $body, 'generation' => (int) $row['generation']];
    } catch (Throwable) {
        if ($started && $db->inTransaction()) $db->rollBack();
        return $notFound;
    }
}

/** Pure GET/HEAD response mapping shared by the HTTP wrapper and regression tests. */
function m3ConfigFeedResponseForMethod(PDO $db, array $query, string $method, ?string $ifNoneMatch = null, ?string $xIfNoneMatch = null, ?int $now = null): array
{
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        return ['status' => 405, 'headers' => ['Allow' => 'GET, HEAD'], 'body' => ''];
    }
    $tag = $ifNoneMatch ?? $xIfNoneMatch;
    $response = m3ConfigResponse($db, $query, $tag, $now);
    if ($method === 'HEAD' || $response['status'] === 304) $response['body'] = '';
    return $response;
}

function m3ServeConfigFeed(PDO $db, array $query, string $method, ?string $ifNoneMatch = null, ?string $xIfNoneMatch = null): never
{
    $response = m3ConfigFeedResponseForMethod($db, $query, $method, $ifNoneMatch, $xIfNoneMatch);
    http_response_code($response['status']);
    foreach ($response['headers'] as $name => $value) header($name . ': ' . $value);
    if ($response['body'] !== '') echo $response['body'];
    exit;
}

/* -------------------------------------------------------------------------
 * Private preview tokens and responses (never persisted on the device)
 * ---------------------------------------------------------------------- */

function m3CreatePreviewToken(PDO $db, array $user, int $draftRevision): array
{
    m3AssertAllowed($user, 'm3_preview_create');
    return locked($db, function () use ($db, $user, $draftRevision): array {
        m3Prepare($db);
        $current = m3Draft($db);
        if ($current['revision'] !== $draftRevision) throw new InvalidArgumentException('Preview must bind to the current draft revision.');
        $body = m3DraftRevisionBody($db, $draftRevision);
        if ($body === null) throw new InvalidArgumentException('Draft revision snapshot is missing.');
        m3ValidateDraft($body, $db, true);
        $token = bin2hex(random_bytes(24));
        $now = time();
        $expires = $now + M3_PREVIEW_TTL;
        $db->prepare('INSERT INTO m3_preview_tokens(token_hash, actor, draft_revision, created_at, expires_at, revoked_at) VALUES(?,?,?,?,?,NULL)')
            ->execute([hash('sha256', $token), m3Actor($user), $draftRevision, $now, $expires]);
        // Bound the private table even if a browser retries many times.
        $db->exec('DELETE FROM m3_preview_tokens WHERE expires_at < ' . ($now - 86400));
        m3Event($db, m3Actor($user), 'm3.preview.create', 'm3_preview', 'draft:' . $draftRevision, 'expires=' . $expires, 'success', $draftRevision);
        return ['token' => $token, 'expiresAt' => $expires, 'draftRevision' => $draftRevision];
    });
}

function m3RevokePreviewToken(PDO $db, array $user, string $token): bool
{
    m3AssertAllowed($user, 'm3_preview_create');
    if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) return false;
    m3Tables($db);
    $stmt = $db->prepare('UPDATE m3_preview_tokens SET revoked_at=? WHERE token_hash=? AND actor=? AND revoked_at IS NULL');
    $stmt->execute([time(), hash('sha256', $token), m3Actor($user)]);
    if ($stmt->rowCount() > 0) m3Event($db, m3Actor($user), 'm3.preview.revoke', 'm3_preview', 'token', 'revoked', 'success', 0);
    return $stmt->rowCount() > 0;
}

/**
 * Returns the authenticated preview response or a safe non-enumerating denial.
 * The caller must have an active owner session; the token alone is not enough.
 */
function m3PreviewResponse(PDO $db, string $token, ?array $user, ?int $now = null): array
{
    $headers = [
        'Content-Type' => 'application/json; charset=utf-8',
        'Cache-Control' => 'private, no-store, max-age=0',
        'Pragma' => 'no-cache',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
        'Cross-Origin-Resource-Policy' => 'same-origin',
        'Vary' => 'Cookie',
    ];
    if (!m3Enabled() || $user === null || ($user['role'] ?? '') !== 'owner' ||
        (function_exists('allowedAction') && !allowedAction($user, 'm3_preview_view', 'm3_release'))) {
        return ['status' => 403, 'headers' => $headers, 'body' => encode(['error' => 'forbidden'])];
    }
    if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) return ['status' => 403, 'headers' => $headers, 'body' => encode(['error' => 'forbidden'])];
    try {
        m3Tables($db);
        $now ??= time();
        $stmt = $db->prepare('SELECT * FROM m3_preview_tokens WHERE token_hash=?');
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $row['revoked_at'] !== null || (int) $row['expires_at'] <= $now || (string) $row['actor'] !== m3Actor($user)) {
            return ['status' => 403, 'headers' => $headers, 'body' => encode(['error' => 'forbidden'])];
        }
        $body = m3DraftRevisionBody($db, (int) $row['draft_revision']);
        if ($body === null) return ['status' => 404, 'headers' => $headers, 'body' => encode(['error' => 'not_found'])];
        // M5-05: the preview of a campaign shows what its approval would send, not the whole draft.
        $payload = ($row['campaign'] ?? null) !== null ? campaignPreviewPayload($db, $row, $now) : m3BuildPayload($db, $body, 0, true, m3DraftSchema($body, $db));
        $schema = $payload['schemaVersion'];
        $payloadJson = m3CanonicalJson($payload);
        if (strlen($payloadJson) > M3_MAX_PAYLOAD_BYTES) throw new InvalidArgumentException('Preview payload exceeds quota.');
        $manifest = [
            'schemaVersion' => $schema, 'kind' => 'madar-config-manifest', 'preview' => true,
            'generation' => 0, 'renderer' => 'flutter',
            'requiredCapabilities' => array_merge(m3RequiredCapabilities($schema), [M3_PREVIEW_TAB_CAPABILITY]),
            'payloadSha256' => hash('sha256', $payloadJson), 'issuedAt' => (int) $row['created_at'],
            'draftRevision' => (int) $row['draft_revision'], 'expiresAt' => (int) $row['expires_at'],
        ];
        $envelope = ['version' => 1, 'preview' => true, 'manifest' => $manifest, 'payload' => $payload, 'signature' => null];
        return ['status' => 200, 'headers' => $headers, 'body' => encode($envelope)];
    } catch (Throwable) {
        return ['status' => 404, 'headers' => $headers, 'body' => encode(['error' => 'not_found'])];
    }
}

function m3ServePreviewResponse(array $response): never
{
    http_response_code($response['status']);
    foreach ($response['headers'] as $name => $value) header($name . ': ' . $value);
    if ($response['status'] !== 304) echo $response['body'];
    exit;
}

/** Parses a UTC datetime-local form field into a unix timestamp. */
function m3ParseUtcTimeField(string $value, string $label): ?int
{
    $value = trim($value);
    if ($value === '') return null;
    foreach (['!Y-m-d\TH:i', '!Y-m-d\TH:i:s', '!Y-m-d'] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
            $stamp = $date->getTimestamp();
            if ($stamp <= 0 || $stamp > 4102444800) throw new InvalidArgumentException($label . ' is out of range.');
            return $stamp;
        }
    }
    throw new InvalidArgumentException($label . ' is not a valid UTC time.');
}

function m3DecodeJsonField(string $field, string $label, int $maxBytes = 262144): mixed
{
    $raw = field($field);
    if ($raw === '' || strlen($raw) > $maxBytes) throw new InvalidArgumentException($label . ' is empty or exceeds the size limit.');
    try {
        return json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException($label . ' is not valid JSON.');
    }
}

function m3DecodeJsonObjectField(string $field, string $label, int $maxBytes = 262144): array
{
    $value = m3DecodeJsonField($field, $label, $maxBytes);
    if (!is_array($value) || (array_is_list($value) && $value !== [])) throw new InvalidArgumentException($label . ' must be a JSON object.');
    return $value;
}

/** Admin POST dispatcher for the single M3 owner screen. All writes remain draft/staged. */
function m3AdminAction(PDO $db, array $user, string $section, string $action): string
{
    m3AssertAllowed($user, $action, $section);
    if ($section !== 'm3_release') throw new InvalidArgumentException('M3 actions belong to the M3 release section.');
    m3Prepare($db);
    switch ($action) {
        case 'm3_draft_save':
            $body = m3DecodeJsonObjectField('draft_json', 'M3 draft JSON', 300000);
            $saved = m3SaveDraft($db, $user, $body, integer(field('revision'), 1, PHP_INT_MAX), field('reason'));
            return m3L('تم حفظ مسودة التكوين (مراجعة ' . $saved['revision'] . ') دون نشر.', 'Configuration draft saved (revision ' . $saved['revision'] . ') without publishing.');

        case 'm3_home_move':
            $item = field('item');
            $direction = field('direction') === 'up' ? -1 : 1;
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($item, $direction): array {
                $draft['home']['enabled'] = true;
                $index = null;
                foreach ($draft['home']['sections'] as $i => $row) if (($row['id'] ?? '') === $item) { $index = $i; break; }
                if ($index === null) throw new InvalidArgumentException('Home section not found.');
                $target = $index + $direction;
                if ($target < 0 || $target >= count($draft['home']['sections'])) throw new InvalidArgumentException('Home section is already at the edge.');
                $row = $draft['home']['sections'][$index];
                array_splice($draft['home']['sections'], $index, 1);
                array_splice($draft['home']['sections'], $target, 0, [$row]);
                return $draft;
            }, 'home move ' . $item);
            return m3L('تم تحريك قسم الرئيسية.', 'Home section moved.') . ' (' . $saved['revision'] . ')';

        case 'm3_home_toggle':
            $item = field('item');
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($item): array {
                $draft['home']['enabled'] = true;
                $found = false;
                foreach ($draft['home']['sections'] as &$row) {
                    if (($row['id'] ?? '') === $item) { $row['visible'] = !($row['visible'] ?? true); $found = true; break; }
                }
                unset($row);
                if (!$found) throw new InvalidArgumentException('Home section not found.');
                return $draft;
            }, 'home visibility ' . $item);
            return m3L('تم تغيير ظهور قسم الرئيسية.', 'Home section visibility changed.') . ' (' . $saved['revision'] . ')';

        case 'm3_home_duplicate':
            $item = field('item');
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($item): array {
                $draft['home']['enabled'] = true;
                foreach ($draft['home']['sections'] as $i => $row) {
                    if (($row['id'] ?? '') !== $item) continue;
                    if (!in_array($row['component'], m3DuplicatableComponents(), true)) throw new InvalidArgumentException('This Home component cannot be duplicated.');
                    $copy = $row;
                    $copy['id'] = substr($row['id'], 0, 48) . '-copy-' . bin2hex(random_bytes(3));
                    array_splice($draft['home']['sections'], $i + 1, 0, [$copy]);
                    return $draft;
                }
                throw new InvalidArgumentException('Home section not found.');
            }, 'home duplicate ' . $item);
            return m3L('تم نسخ قسم الرئيسية.', 'Home section duplicated.') . ' (' . $saved['revision'] . ')';

        case 'm3_home_title':
            $item = field('item');
            $ar = trim(field('title_ar'));
            $en = trim(field('title_en'));
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($item, $ar, $en): array {
                $draft['home']['enabled'] = true;
                $found = false;
                foreach ($draft['home']['sections'] as &$row) {
                    if (($row['id'] ?? '') === $item) { $row['title'] = ['ar' => $ar, 'en' => $en]; $found = true; break; }
                }
                unset($row);
                if (!$found) throw new InvalidArgumentException('Home section not found.');
                return $draft;
            }, 'home title ' . $item);
            return m3L('تم تحديث عنوان القسم.', 'Home section title updated.') . ' (' . $saved['revision'] . ')';

        case 'm3_home_reset':
            $saved = m3MutateDraft($db, $user, static function (array $draft): array {
                $draft['home'] = ['enabled' => false, 'sections' => m3DefaultHomeSections(), 'shortcuts' => m3DefaultHomeShortcuts(), 'cards' => [], 'tabs' => m3DefaultHomeTabs()];
                return $draft;
            }, 'home reset to bundled default');
            return m3L('تمت إعادة الرئيسية للافتراضي المجمّع.', 'Home was reset to bundled defaults.') . ' (' . $saved['revision'] . ')';

        case 'm3_home_list_save':
            $kind = field('list_kind');
            if (!in_array($kind, ['sections', 'shortcuts', 'cards', 'tabs'], true)) throw new InvalidArgumentException('Unknown Home editor list.');
            $list = m3DecodeJsonField('list_json', 'Home list JSON', 180000);
            if (!is_array($list) || !array_is_list($list)) throw new InvalidArgumentException('Home editor list must be a JSON array.');
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($kind, $list): array {
                $draft['home']['enabled'] = true;
                $draft['home'][$kind] = $list;
                return $draft;
            }, 'home ' . $kind . ' saved');
            return m3L('تم حفظ قائمة الرئيسية.', 'Home list saved.') . ' (' . $saved['revision'] . ')';

        case 'm3_home_enable':
        case 'm3_home_disable':
            $enabled = $action === 'm3_home_enable';
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($enabled): array {
                $draft['home']['enabled'] = $enabled;
                return $draft;
            }, $enabled ? 'home layout enabled in draft' : 'home layout restored to legacy default');
            return m3L('تم تحديث وضع محرر الرئيسية.', 'Home editor mode updated.') . ' (' . $saved['revision'] . ')';

        case 'm3_pair_create':
            $pair = m3PairCreate($db, $user, field('name_ar'), field('name_en'), field('light_theme'), field('dark_theme'));
            return m3L('تم إنشاء زوج السمات في المسودة: ', 'Design pair created in draft: ') . $pair['id'];

        case 'm3_pair_activate':
            $res = m3PairActivate($db, $user, field('pair'));
            return m3L('تم اختيار زوج السمات في المسودة؛ يلزم إصدار موقّع للتفعيل على الأجهزة.', 'Design pair selected in draft; a signed release is still needed on devices.') . ' (' . $res['draft']['revision'] . ')';

        case 'm3_pair_deactivate':
            $res = m3PairDeactivate($db, $user);
            return m3L('تم الرجوع للزوج الافتراضي في المسودة.', 'Draft reverted to the default pair.') . ' (' . $res['revision'] . ')';

        case 'm3_design_tokens_save':
            $tokens = m3DecodeJsonObjectField('tokens_json', 'Design tokens JSON');
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($tokens): array {
                $draft['design']['tokens'] = $tokens;
                $draft['design']['enabled'] = true;
                return $draft;
            }, 'design tokens saved');
            return m3L('تم حفظ رموز التصميم في المسودة.', 'Design tokens saved in draft.') . ' (' . $saved['revision'] . ')';

        case 'm3_design_artwork_save':
            $artwork = m3DecodeJsonObjectField('artwork_json', 'Artwork JSON');
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($artwork): array {
                $draft['design']['artwork'] = $artwork;
                $draft['design']['enabled'] = true;
                return $draft;
            }, 'brand artwork saved');
            return m3L('تم حفظ مواضع الهوية في المسودة.', 'Brand artwork slots saved in draft.') . ' (' . $saved['revision'] . ')';

        case 'm3_design_splash_save':
            $duration = integer(field('splash_duration'), 0, 1800);
            $transition = field('splash_transition');
            $loaderStyle = field('loader_style');
            $loaderEnabled = field('loader_enabled') === '1';
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($duration, $transition, $loaderStyle, $loaderEnabled): array {
                $draft['design']['enabled'] = true;
                $draft['design']['splash'] = ['durationMs' => $duration, 'skippable' => true, 'transition' => $transition];
                $draft['design']['loader'] = ['enabled' => $loaderEnabled, 'style' => $loaderStyle];
                return $draft;
            }, 'splash and loader saved');
            return m3L('تم حفظ إعدادات شاشة البدء والمؤشر.', 'Splash and loader settings saved.') . ' (' . $saved['revision'] . ')';

        case 'm3_features_save':
            $features = m3DecodeJsonObjectField('features_json', 'Feature controls JSON');
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($features): array {
                $draft['features'] = $features;
                return $draft;
            }, 'feature controls saved');
            return m3L('تم حفظ أعلام الميزات والصيانة والتوزيع في المسودة.', 'Feature flags, maintenance and rollout saved in draft.') . ' (' . $saved['revision'] . ')';

        case 'm3_update_policy_save':
            $policy = [
                'playOnly' => true,
                'minSupportedBuild' => integer(field('min_supported_build'), 0, 2100000000),
                'recommendedBuild' => integer(field('recommended_build'), 0, 2100000000),
                'mandatoryFrom' => m3ParseUtcTimeField(field('mandatory_from'), 'Mandatory-from time'),
                'expiresAt' => m3ParseUtcTimeField(field('expires_at'), 'Expiry time'),
                'offlineGraceHours' => integer(field('offline_grace_hours'), 0, 168),
            ];
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($policy): array {
                $draft['updatePolicy'] = $policy;
                return $draft;
            }, 'update policy saved');
            return m3L('تم حفظ سياسة التحديث في المسودة.', 'Update policy saved in draft.') . ' (' . $saved['revision'] . ')';

        case 'm3_search_save':
            $split = static function (string $value): array {
                $out = [];
                foreach (preg_split('/[\r\n,]+/', $value) ?: [] as $id) {
                    $id = trim($id);
                    if ($id !== '') $out[] = $id;
                }
                return $out;
            };
            $search = ['hiddenIds' => $split(field('hidden_ids')), 'withdrawnIds' => $split(field('withdrawn_ids'))];
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($search): array {
                $draft['search'] = $search;
                return $draft;
            }, 'search gates saved');
            return m3L('تم حفظ بوابات البحث في المسودة.', 'Search gates saved in draft.') . ' (' . $saved['revision'] . ')';

        case 'm3_rollout_save':
            $rollout = ['campaign' => field('campaign'), 'percent' => integer(field('percent'), 0, 100)];
            $saved = m3MutateDraft($db, $user, static function (array $draft) use ($rollout): array {
                $draft['rollout'] = $rollout;
                return $draft;
            }, 'rollout saved');
            return m3L('تم حفظ نطاق التوزيع في المسودة.', 'Rollout settings saved in draft.') . ' (' . $saved['revision'] . ')';

        case 'm3_key_register':
            $key = m3RegisterKey($db, $user, field('key_id'), field('public_pem'), 'active', null, null, field('note'));
            return m3L('تم تسجيل مفتاح التحقق العام: ', 'Public verification key registered: ') . $key['key_id'];

        case 'm3_key_rotate':
            $res = m3RotateKey($db, $user, field('old_key_id'), field('new_key_id'), field('public_pem'));
            return m3L('تم تدوير المفتاح؛ القديم متقاعد والجديد نشط.', 'Key rotated; the old key is retired and the new one active.');

        case 'm3_key_status':
            $key = m3KeySetStatus($db, $user, field('key_id'), field('status'));
            return m3L('تم تحديث حالة المفتاح: ', 'Key status updated: ') . $key['key_id'] . ' (' . $key['status'] . ')';

        case 'm3_release_create':
            $maxRaw = trim(field('max_build'));
            $max = $maxRaw === '' ? null : integer($maxRaw, 0, 2100000000);
            $res = m3CreateRelease($db, $user, field('channel'), field('platform'), integer(field('min_build'), 0, 2100000000), $max, field('reason'));
            return m3L('تم إنشاء إصدار موقّع في حالة انتظار التفعيل (جيل ', 'Signed release staged for activation (generation ') . $res['release']['generation'] . ', sha256 ' . $res['release']['payload_sha256'] . ').';

        case 'm3_release_activate':
            $res = m3ActivateRelease($db, $user, integer(field('generation'), 1, 2100000000), field('reason'));
            return m3L('تم تفعيل الإصدار الموقّع (جيل ', 'Signed release activated (generation ') . $res['release']['generation'] . ').';

        case 'm3_release_rollback':
            $target = integer(field('generation'), 1, 2100000000);
            $res = m3RollbackTo($db, $user, $target, field('reason'));
            return m3L('تم الرجوع بإصدار موقّع أعلى جيلًا (جيل ', 'Rolled back through a higher signed generation (generation ') . $res['release']['generation'] . ', from ' . $target . ').';

        case 'm3_release_revoke':
            $res = m3RevokeRelease($db, $user, integer(field('generation'), 1, 2100000000), field('reason'));
            return m3L('تم سحب الإصدار من التغذية.', 'Release revoked from the feed.') . ' (' . $res['generation'] . ')';

        case 'm3_preview_create':
            $current = m3Draft($db);
            $token = m3CreatePreviewToken($db, $user, $current['revision']);
            $_SESSION['m3_preview_token'] = $token['token'];
            return m3L('تم إنشاء رابط معاينة خاصة مؤقت (15 دقيقة) لمراجعة المسودة داخل نفس محرك Flutter.', 'Private preview token created for 15 minutes using the same Flutter renderer.');

        case 'm3_preview_revoke':
            if (m3RevokePreviewToken($db, $user, field('token'))) {
                unset($_SESSION['m3_preview_token']);
                return m3L('تم إلغاء رابط المعاينة الخاصة.', 'Private preview token revoked.');
            }
            return m3L('لا يوجد رابط معاينة نشط.', 'No active preview token.');

        case 'm3_asset_withdraw':
            $res = m3WithdrawAsset($db, $user, field('asset_key'), field('note'));
            return m3L('تم سحب الأصل من الاستخدام في الإصدارات القادمة والرجوع.', 'Asset withdrawn from future releases and rollback.') . ' (' . substr($res['assetKey'], 0, 80) . ')';

        default:
            throw new InvalidArgumentException('Unknown M3 action.');
    }
}
