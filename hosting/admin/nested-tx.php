<?php
declare(strict_types=1);

/*
 * One write transaction, or a savepoint inside the one already open here. PDO::inTransaction() does not see a raw
 * SQLite BEGIN, so the depth is tracked per connection. Used by the domains that open their own transaction and must
 * also be able to run inside the publication gate (m1-publish-m4.php), which rolls the whole trial back.
 */
function nestedTx(PDO $db, callable $work): mixed
{
    static $depth = null;
    $depth ??= new WeakMap();
    if (($depth[$db] ?? 0) > 0) {
        $name = 'nested_' . bin2hex(random_bytes(4));
        $db->exec('SAVEPOINT ' . $name);
        $depth[$db]++;
        try {
            $result = $work();
            $db->exec('RELEASE ' . $name);
            return $result;
        } catch (Throwable $error) {
            try { $db->exec('ROLLBACK TO ' . $name); $db->exec('RELEASE ' . $name); } catch (Throwable) { /* SQLite already ended the whole transaction; the first error is the one to report */ }
            throw $error;
        } finally {
            $depth[$db]--;
        }
    }
    $db->exec('BEGIN IMMEDIATE');
    $depth[$db] = 1;
    try {
        $result = $work();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $error) {
        try { $db->exec('ROLLBACK'); } catch (Throwable) { /* no open transaction is left */ }
        throw $error;
    } finally {
        $depth[$db] = 0;
    }
}
