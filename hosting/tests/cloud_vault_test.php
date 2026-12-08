<?php
declare(strict_types=1);

require __DIR__ . '/../admin/cloud-vault.php';

function storage(): string {
    static $dir = null;
    if ($dir === null) { $dir = sys_get_temp_dir() . '/madar-cloud-test-' . bin2hex(random_bytes(4)); @mkdir($dir . '/cloud', 0700, true); }
    return $dir;
}

function assert_true(bool $v, string $m): void { if (!$v) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }
function assert_eq($a, $b, string $m): void { if ($a !== $b) { fwrite(STDERR, "FAIL: $m\n expected=" . var_export($b, true) . "\n actual=" . var_export($a, true) . "\n"); exit(1); } }

$root = storage();
$src = $root . '/plain.bin';
$enc = $root . '/plain.bin.madarbox';
$dec = $root . '/plain.out.bin';

// empty file
file_put_contents($src, '');
$meta = cloudEncryptFile($src, $enc);
$meta2 = cloudDecryptFile($enc, $dec);
assert_eq(hash_file('sha256', $dec), hash_file('sha256', $src), 'empty roundtrip');
assert_eq($meta['size_plain'], 0, 'empty size');
assert_eq($meta['sha256_plain'], $meta2['sha256_plain'], 'empty hash');

// small file
file_put_contents($src, "hello مرحبا\n" . str_repeat('A', 1000));
$meta = cloudEncryptFile($src, $enc);
$meta2 = cloudDecryptFile($enc, $dec);
assert_eq(file_get_contents($dec), file_get_contents($src), 'small roundtrip');
assert_eq($meta['sha256_plain'], hash('sha256', file_get_contents($src)), 'small hash');

// multi-chunk file (force small chunks)
$big = random_bytes(1024 * 64 + 333);
file_put_contents($src, $big);
$meta = cloudEncryptFile($src, $enc, null, 8192);
assert_true($meta['chunks'] > 1, 'multi chunk');
$meta2 = cloudDecryptFile($enc, $dec);
assert_eq(hash_file('sha256', $dec), hash_file('sha256', $src), 'big roundtrip');
assert_eq($meta['sha256_plain'], $meta2['sha256_plain'], 'big hash');

// tamper detection
$bytes = file_get_contents($enc);
$bytes[strlen($bytes) - 10] = chr(ord($bytes[strlen($bytes) - 10]) ^ 0xFF);
file_put_contents($enc, $bytes);
$failed = false;
try { cloudDecryptFile($enc, $dec); } catch (Throwable $e) { $failed = true; }
assert_true($failed, 'tamper detected');

// wrong key
$dek2 = random_bytes(32);
file_put_contents($src, 'secret-data');
cloudEncryptFile($src, $enc, $dek2);
$failed = false;
try { cloudDecryptFile($enc, $dec, random_bytes(32)); } catch (Throwable $e) { $failed = true; }
assert_true($failed, 'wrong key detected');

// key wrap
$wrap = cloudWrapDek('test-passphrase-123');
$dek = cloudUnwrapDek('test-passphrase-123', $wrap);
assert_eq(hash('sha256', $dek), $wrap['fingerprint'], 'wrap roundtrip');
$failed = false;
try { cloudUnwrapDek('wrong-passphrase-123', $wrap); } catch (Throwable $e) { $failed = true; }
assert_true($failed, 'wrong passphrase');

echo "OK\n";

