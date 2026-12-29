<?php
declare(strict_types=1);

/**
 * Accounts: several people sign in, each with a role and a password. The
 * columns totp_* belong to the sign-in codes the owner had removed; nothing reads them.
 */
const ROLES = ['owner' => 'المالك', 'reviewer' => 'مراجع شرعي', 'editor' => 'محرر'];

function usersTable(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY, username TEXT NOT NULL UNIQUE, password TEXT NOT NULL,
        role TEXT NOT NULL, totp_secret TEXT, totp_last INTEGER NOT NULL DEFAULT 0,
        disabled INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL
    )');
    // The single account from before becomes the owner.
    if ((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
        $hash = accountPassword($db);
        if ($hash !== false) {
            $db->prepare('INSERT INTO users (id, username, password, role, created) VALUES (1, ?, ?, ?, ?)')
                ->execute(['owner', $hash, 'owner', time()]);
        }
    }
}

function userById(PDO $db, int $id): ?array
{
    $query = $db->prepare('SELECT * FROM users WHERE id = ? AND disabled = 0');
    $query->execute([$id]);
    return $query->fetch() ?: null;
}

/**
 * Signs a user in. Failures are counted per address and per account, so
 * guessing one account from many addresses is slowed too.
 */
function signIn(PDO $db): ?array
{
    $username = strtolower(field('username')) ?: 'owner';
    $password = $_POST['password'] ?? '';
    if (!is_string($password) || strlen($password) > 72) {
        return null;
    }
    $buckets = [
        hash('sha256', 'login|' . ($_SERVER['REMOTE_ADDR'] ?? 'local')),
        hash('sha256', 'account|' . $username),
    ];
    $now = time();
    return locked($db, function () use ($db, $username, $password, $buckets, $now): ?array {
        $limits = [8, 20];
        foreach ($buckets as $index => $bucket) {
            $query = $db->prepare('SELECT started, count FROM auth_attempts WHERE bucket = ?');
            $query->execute([$bucket]);
            $row = $query->fetch();
            if ($row !== false && $now - (int) $row['started'] < 600 && (int) $row['count'] >= $limits[$index]) {
                return null;
            }
        }
        $query = $db->prepare('SELECT * FROM users WHERE username = ? AND disabled = 0');
        $query->execute([$username]);
        $user = $query->fetch() ?: null;
        $ok = $user !== null && password_verify($password, $user['password']);
        foreach ($buckets as $bucket) {
            if ($ok) {
                $db->prepare('DELETE FROM auth_attempts WHERE bucket = ?')->execute([$bucket]);
                continue;
            }
            $query = $db->prepare('SELECT started, count FROM auth_attempts WHERE bucket = ?');
            $query->execute([$bucket]);
            $row = $query->fetch();
            $recent = $row !== false && $now - (int) $row['started'] < 600;
            $db->prepare('INSERT INTO auth_attempts (bucket, started, count) VALUES (?, ?, ?) '
                . 'ON CONFLICT(bucket) DO UPDATE SET started = excluded.started, count = excluded.count')
                ->execute([$bucket, $recent ? (int) $row['started'] : $now, $recent ? (int) $row['count'] + 1 : 1]);
        }
        if ($ok && function_exists('m1Enabled') && m1Enabled()) {
            $user['generation'] = m1Epoch($db, (int) $user['id']);
        }
        return $ok ? $user : null;
    });
}

/** Account changes by the signed-in user; returns the notice. */
function changeAccount(PDO $db, array $user, string $action): string
{
    $verifyPassword = function () use ($user): void {
        $current = $_POST['current_password'] ?? '';
        if (!is_string($current) || !password_verify($current, $user['password'])) {
            throw new InvalidArgumentException('كلمة المرور الحالية غير صحيحة.');
        }
    };
    if ($action === 'password_change') {
        $verifyPassword();
        $next = $_POST['new_password'] ?? '';
        if (!is_string($next) || strlen($next) < 12 || strlen($next) > 72) {
            throw new InvalidArgumentException('اختر كلمة مرور من ١٢ حرفًا على الأقل.');
        }
        if ($next !== ($_POST['confirm_password'] ?? '')) {
            throw new InvalidArgumentException('تأكيد كلمة المرور لا يطابقها.');
        }
        if (password_verify($next, $user['password'])) {
            throw new InvalidArgumentException('اختر كلمة مرور مختلفة عن الحالية.');
        }
        $hash = password_hash($next, PASSWORD_DEFAULT);
        $db->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([$hash, $user['id']]);
        if ((int) $user['id'] === 1) {
            // Kept in step with the original single account.
            $db->prepare('UPDATE admin SET password = ? WHERE id = 1')->execute([$hash]);
        }
        return 'تم تغيير كلمة المرور.';
    }
    throw new InvalidArgumentException('الإجراء غير متاح.');
}
