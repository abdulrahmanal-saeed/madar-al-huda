<?php
declare(strict_types=1);

/*
 * Client-side authenticated encryption for cloud backups.
 *
 * Container format (MADARBOX1):
 *   magic(9) = "MADARBOX1"
 *   version(1) = 0x01
 *   kdf_len(2, BE) + kdf_json
 *   nonce_prefix(8) + chunk_plain_size(4, BE) + chunk_count(8, BE)
 *   repeated chunks: cipher_len(4, BE) + nonce_prefix(8) + counter(4, BE) + tag(16) + ciphertext(cipher_len)
 *
 * Each chunk is AES-256-GCM over <= 1 MiB of plaintext. A fresh random 96-bit
 * nonce is derived as nonce_prefix || counter for every chunk, so a key+prefix
 * pair is never reused across chunks. The GCM AAD binds magic+version+counter,
 * so chunks cannot be reordered or spliced silently. The per-chunk GCM tag
 * authenticates ciphertext+AAD; any tampering fails decryption.
 *
 * The data-encryption key (DEK) is 32 random bytes stored in private storage
 * (0600). An optional passphrase-wrapped copy (MADARKEY1) is stored for
 * disaster recovery: PBKDF2-HMAC-SHA256 derives a wrapping key, then wraps the
 * DEK with AES-256-GCM.
 */

const CLOUD_VAULT_MAGIC = "MADARBOX1";
const CLOUD_VAULT_VERSION = 1;
const CLOUD_VAULT_CHUNK = 1048576; // 1 MiB plaintext per chunk
const CLOUD_KEY_MAGIC = "MADARKEY1";
const CLOUD_KDF_ITERS = 210000;

function cloudStorageDir(): string
{
    $dir = storage() . '/cloud';
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir)) {
        throw new RuntimeException('The cloud storage folder is unavailable');
    }
    @chmod($dir, 0700);
    return $dir;
}

function cloudConfigPath(string $name): string
{
    if (!preg_match('/\A[a-z0-9._-]{1,80}\z/', $name)) throw new InvalidArgumentException('Invalid cloud config name');
    return cloudStorageDir() . '/' . $name;
}

function cloudReadJson(string $path): ?array
{
    if (!is_file($path) || is_link($path)) return null;
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') return null;
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function cloudWriteJsonAtomic(string $path, array $data): void
{
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) throw new RuntimeException('Cloud config could not be encoded');
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);
        throw new RuntimeException('Cloud config could not be written');
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('Cloud config could not be stored');
    }
}

function cloudB64(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function cloudB64Dec(string $text): string
{
    $pad = strlen($text) % 4;
    $bin = base64_decode(strtr($text, '-_', '+/') . ($pad ? str_repeat('=', 4 - $pad) : ''), true);
    if (!is_string($bin)) throw new InvalidArgumentException('Invalid base64 value');
    return $bin;
}

function cloudRandom(int $bytes): string
{
    $r = random_bytes($bytes);
    if (!is_string($r) || strlen($r) !== $bytes) throw new RuntimeException('Random source failed');
    return $r;
}

/** @return array{version:int,created_at:int,dek:string,fingerprint:string,dek_raw:string} */
function cloudLoadOrCreateDek(): array
{
    $path = cloudConfigPath('vault.key');
    $existing = cloudReadJson($path);
    if (is_array($existing) && isset($existing['dek']) && is_string($existing['dek'])) {
        $dek = cloudB64Dec($existing['dek']);
        if (strlen($dek) !== 32) throw new RuntimeException('The cloud encryption key is invalid');
        $existing['dek_raw'] = $dek;
        $existing['fingerprint'] = hash('sha256', $dek);
        return $existing;
    }
    $dek = cloudRandom(32);
    $record = [
        'version' => 1,
        'created_at' => time(),
        'dek' => cloudB64($dek),
        'fingerprint' => hash('sha256', $dek),
    ];
    cloudWriteJsonAtomic($path, $record);
    @chmod($path, 0600);
    $record['dek_raw'] = $dek;
    return $record;
}

function cloudDek(): string
{
    return cloudLoadOrCreateDek()['dek_raw'];
}

function cloudKeyFingerprint(): string
{
    return (string) cloudLoadOrCreateDek()['fingerprint'];
}

function cloudHasPassphraseWrap(): bool
{
    return is_file(cloudConfigPath('vault.recovery.json'));
}

function cloudWrapDek(string $passphrase): array
{
    if (strlen($passphrase) < 12) throw new InvalidArgumentException('The recovery passphrase must be at least 12 characters');
    $dek = cloudDek();
    $salt = cloudRandom(16);
    $nonce = cloudRandom(12);
    $wrapKey = hash_pbkdf2('sha256', $passphrase, $salt, CLOUD_KDF_ITERS, 32, true);
    $tag = '';
    $cipher = openssl_encrypt($dek, 'aes-256-gcm', $wrapKey, OPENSSL_RAW_DATA, $nonce, $tag, CLOUD_KEY_MAGIC, 16);
    if (!is_string($cipher) || strlen($tag) !== 16) throw new RuntimeException('The recovery key could not be wrapped');
    $record = [
        'format' => CLOUD_KEY_MAGIC,
        'version' => 1,
        'created_at' => time(),
        'fingerprint' => hash('sha256', $dek),
        'kdf' => ['name' => 'pbkdf2-sha256', 'iters' => CLOUD_KDF_ITERS, 'salt' => cloudB64($salt)],
        'cipher' => ['algo' => 'aes-256-gcm', 'nonce' => cloudB64($nonce), 'tag' => cloudB64($tag), 'ct' => cloudB64($cipher)],
    ];
    cloudWriteJsonAtomic(cloudConfigPath('vault.recovery.json'), $record);
    return $record;
}

function cloudUnwrapDek(string $passphrase, array $record): string
{
    if (($record['format'] ?? '') !== CLOUD_KEY_MAGIC) throw new InvalidArgumentException('Invalid recovery record');
    $kdf = is_array($record['kdf'] ?? null) ? $record['kdf'] : [];
    $c = is_array($record['cipher'] ?? null) ? $record['cipher'] : [];
    $salt = cloudB64Dec((string) ($kdf['salt'] ?? ''));
    $iters = (int) ($kdf['iters'] ?? 0);
    if ($iters < 100000 || strlen($salt) < 16) throw new InvalidArgumentException('Invalid recovery record');
    $wrapKey = hash_pbkdf2('sha256', $passphrase, $salt, $iters, 32, true);
    $dek = openssl_decrypt(
        cloudB64Dec((string) ($c['ct'] ?? '')),
        'aes-256-gcm',
        $wrapKey,
        OPENSSL_RAW_DATA,
        cloudB64Dec((string) ($c['nonce'] ?? '')),
        cloudB64Dec((string) ($c['tag'] ?? '')),
        CLOUD_KEY_MAGIC
    );
    if (!is_string($dek) || strlen($dek) !== 32) throw new RuntimeException('The recovery passphrase is incorrect or the record is damaged');
    return $dek;
}

function cloudInstallDek(string $dek): void
{
    if (strlen($dek) !== 32) throw new InvalidArgumentException('Invalid DEK length');
    $record = ['version' => 1, 'created_at' => time(), 'dek' => cloudB64($dek), 'fingerprint' => hash('sha256', $dek)];
    cloudWriteJsonAtomic(cloudConfigPath('vault.key'), $record);
    @chmod(cloudConfigPath('vault.key'), 0600);
}

function cloudAad(int $counter): string
{
    return CLOUD_VAULT_MAGIC . chr(CLOUD_VAULT_VERSION) . pack('N', $counter);
}

/**
 * Encrypt a local file into a MADARBOX1 container.
 * @return array{sha256_plain:string,size_plain:int,size_cipher:int,chunks:int}
 */
function cloudEncryptFile(string $source, string $dest, ?string $dek = null, int $chunkSize = CLOUD_VAULT_CHUNK): array
{
    $dek = $dek ?? cloudDek();
    $in = @fopen($source, 'rb');
    if ($in === false) throw new RuntimeException('Source file could not be read');
    $out = @fopen($dest, 'wb');
    if ($out === false) { fclose($in); throw new RuntimeException('Encrypted output could not be created'); }
    @chmod($dest, 0600);
    try {
        $plainSize = filesize($source);
        if (!is_int($plainSize) || $plainSize < 0) throw new RuntimeException('Source file size is unknown');
        $chunkCount = (int) max(1, (int) ceil($plainSize / max(1, $chunkSize)));
        $noncePrefix = cloudRandom(8);
        $header = CLOUD_VAULT_MAGIC . chr(CLOUD_VAULT_VERSION);
        $kdf = json_encode(['type' => 'direct'], JSON_UNESCAPED_SLASHES);
        if (!is_string($kdf)) throw new RuntimeException('Header encoding failed');
        $header .= pack('n', strlen($kdf)) . $kdf;
        $header .= $noncePrefix . pack('N', $chunkSize) . pack('J', $chunkCount);
        if (fwrite($out, $header) !== strlen($header)) throw new RuntimeException('Encrypted output could not be written');
        $hash = hash_init('sha256');
        $counter = 0;
        $writtenCipher = strlen($header);
        while (true) {
            $plain = fread($in, $chunkSize);
            if ($plain === false) throw new RuntimeException('Source file could not be read');
            $eof = feof($in);
            if ($plain === '' && $eof) break;
            hash_update($hash, $plain);
            $nonce = $noncePrefix . pack('N', $counter);
            $tag = '';
            $cipher = openssl_encrypt($plain, 'aes-256-gcm', $dek, OPENSSL_RAW_DATA, $nonce, $tag, cloudAad($counter), 16);
            if (!is_string($cipher) || strlen($tag) !== 16) throw new RuntimeException('Encryption failed');
            $frame = pack('N', strlen($cipher)) . $nonce . $tag . $cipher;
            if (fwrite($out, $frame) !== strlen($frame)) throw new RuntimeException('Encrypted output could not be written');
            $writtenCipher += strlen($frame);
            $counter++;
            if ($eof) break;
            if ($counter > $chunkCount + 1) throw new RuntimeException('Encrypted output exceeded the expected size');
        }
        if ($plainSize === 0 && $counter === 0) {
            $nonce = $noncePrefix . pack('N', 0);
            $tag = '';
            $cipher = openssl_encrypt('', 'aes-256-gcm', $dek, OPENSSL_RAW_DATA, $nonce, $tag, cloudAad(0), 16);
            if (!is_string($cipher) || strlen($tag) !== 16) throw new RuntimeException('Encryption failed');
            $frame = pack('N', strlen($cipher)) . $nonce . $tag . $cipher;
            if (fwrite($out, $frame) !== strlen($frame)) throw new RuntimeException('Encrypted output could not be written');
            $writtenCipher += strlen($frame);
            $counter = 1;
        }
        fflush($out);
        return ['sha256_plain' => hash_final($hash), 'size_plain' => $plainSize, 'size_cipher' => $writtenCipher, 'chunks' => $counter];
    } finally {
        fclose($in);
        fclose($out);
    }
}

/**
 * Decrypt a MADARBOX1 container into a local file.
 * @return array{sha256_plain:string,size_plain:int,chunks:int}
 */
function cloudDecryptFile(string $source, string $dest, ?string $dek = null): array
{
    $dek = $dek ?? cloudDek();
    $in = @fopen($source, 'rb');
    if ($in === false) throw new RuntimeException('Encrypted file could not be read');
    $out = @fopen($dest, 'wb');
    if ($out === false) { fclose($in); throw new RuntimeException('Decrypted output could not be created'); }
    @chmod($dest, 0600);
    try {
        $magic = fread($in, 9);
        $ver = fread($in, 1);
        if ($magic !== CLOUD_VAULT_MAGIC || $ver !== chr(CLOUD_VAULT_VERSION)) {
            throw new RuntimeException('Unsupported encrypted backup format');
        }
        $kdfLenBin = fread($in, 2);
        if (!is_string($kdfLenBin) || strlen($kdfLenBin) !== 2) throw new RuntimeException('Encrypted header is damaged');
        $kdfLen = unpack('n', $kdfLenBin)[1];
        $kdf = fread($in, $kdfLen);
        if (!is_string($kdf) || strlen($kdf) !== $kdfLen) throw new RuntimeException('Encrypted header is damaged');
        $fixed = fread($in, 20); // noncePrefix(8) + chunkSize(4) + chunkCount(8)
        if (!is_string($fixed) || strlen($fixed) !== 20) throw new RuntimeException('Encrypted header is damaged');
        $noncePrefix = substr($fixed, 0, 8);
        $chunkSize = unpack('N', substr($fixed, 8, 4))[1];
        $chunkCount = unpack('J', substr($fixed, 12, 8))[1];
        if ($chunkSize < 1 || $chunkSize > 8 * 1024 * 1024) throw new RuntimeException('Encrypted header is invalid');
        if ($chunkCount < 0 || $chunkCount > 100000000) throw new RuntimeException('Encrypted header is invalid');

        $hash = hash_init('sha256');
        $plainSize = 0;
        $chunks = 0;
        for ($i = 0; $i < $chunkCount; $i++) {
            $lenBin = fread($in, 4);
            if ($lenBin === '' || $lenBin === false) throw new RuntimeException('Encrypted file is truncated');
            if (strlen($lenBin) !== 4) throw new RuntimeException('Encrypted file is truncated');
            $cipherLen = unpack('N', $lenBin)[1];
            if ($cipherLen < 0 || $cipherLen > $chunkSize + 1024) throw new RuntimeException('Encrypted chunk is invalid');
            $nonce = fread($in, 12);
            $tag = fread($in, 16);
            $cipher = $cipherLen === 0 ? '' : fread($in, $cipherLen);
            if (!is_string($nonce) || strlen($nonce) !== 12 || !is_string($tag) || strlen($tag) !== 16 || !is_string($cipher) || strlen($cipher) !== $cipherLen) {
                throw new RuntimeException('Encrypted file is truncated');
            }
            $counter = unpack('N', substr($nonce, 8, 4))[1];
            if (substr($nonce, 0, 8) !== $noncePrefix || $counter !== $i) {
                throw new RuntimeException('Encrypted file has invalid chunk ordering');
            }
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', $dek, OPENSSL_RAW_DATA, $nonce, $tag, cloudAad($i));
            if (!is_string($plain)) {
                throw new RuntimeException('Encrypted file failed integrity verification');
            }
            if (strlen($plain) > $chunkSize) throw new RuntimeException('Encrypted chunk is invalid');
            hash_update($hash, $plain);
            $plainSize += strlen($plain);
            $chunks++;
            if (fwrite($out, $plain) !== strlen($plain)) throw new RuntimeException('Decrypted output could not be written');
        }
        $extra = fread($in, 1);
        if ($extra !== '' && $extra !== false) throw new RuntimeException('Encrypted file has trailing data');
        fflush($out);
        return ['sha256_plain' => hash_final($hash), 'size_plain' => $plainSize, 'chunks' => $chunks];
    } finally {
        fclose($in);
        fclose($out);
    }
}

/** SHA-256 of a file, streaming. */
function cloudSha256File(string $path): string
{
    $h = hash_init('sha256');
    $in = @fopen($path, 'rb');
    if ($in === false) throw new RuntimeException('File could not be read for hashing: ' . basename($path));
    try {
        while (!feof($in)) {
            $buf = fread($in, 1048576);
            if ($buf === false) throw new RuntimeException('File could not be read for hashing');
            if ($buf === '') break;
            hash_update($h, $buf);
        }
    } finally {
        fclose($in);
    }
    return hash_final($h);
}

