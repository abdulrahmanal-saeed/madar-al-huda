<?php
declare(strict_types=1);
require_once __DIR__ . '/../admin/m1-publish-m4.php';

if (!function_exists('e')) { function e(string|int $v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); } }
if (!function_exists('controls')) { function controls(string $a, ?int $r = null): void { echo '<input type="hidden" name="action" value="' . e($a) . '">'; } }

/* M4-09 test helpers: an action that changes what readers see answers with a preview first, and runs only when confirmed. */

/** The preview an action answers with; fails when it just ran. [$call] receives the posted fields. */
function m1gPreview(array $post, callable $call): array
{
    $_POST = $post;
    try { $call($post); } catch (M1PublishPreview $needs) { return $needs->preview; }
    throw new RuntimeException('Expected a preview, but the action ran');
}

/** The fields the preview page posts back. */
function m1gFields(array $post, array $preview): array
{
    return ['m4_token' => (string) $preview['token'], 'm4_promise' => $preview['promise'], 'm4_confirmed' => 'yes'] + $post;
}

/** Preview, then confirm, as the owner does on the page. */
function m1gRun(array $post, callable $call): mixed
{
    $preview = m1gPreview($post, $call);
    if ($preview['token'] === null) throw new RuntimeException('Not publishable: ' . $preview['publication']['reason']);
    $_POST = m1gFields($post, $preview);
    return $call($_POST);
}

/** Makes the last database step of the confirmed run fail: a sibling confirmation whose revocation raises. */
function gBreakAfterWrite(PDO $db, string $token): void
{
    $row = $db->query('SELECT * FROM m4_preview_confirmations WHERE token_hash = ' . $db->quote(hash('sha256', $token)))->fetch(PDO::FETCH_ASSOC);
    $row = ['token_hash' => str_repeat('0', 63) . 'a'] + $row;
    unset($row['id']);
    $db->prepare('INSERT OR REPLACE INTO m4_preview_confirmations(' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    $db->exec("CREATE TRIGGER g_late BEFORE UPDATE ON m4_preview_confirmations WHEN OLD.token_hash = '{$row['token_hash']}' BEGIN SELECT RAISE(ABORT, 'synthetic late failure'); END");
}
function gCount(int $add = 0): int { static $n = 0; return $n += $add; }
function g(bool $ok, string $what): void { gCount(1); if (!$ok) throw new RuntimeException('FAILED: ' . $what); }
function gNo(callable $work, string $contains, string $what): void
{
    try { $work(); } catch (M1PublishPreview $e) { throw new RuntimeException('FAILED (got a preview): ' . $what); } catch (Throwable $e) {
        g($contains === '' || str_contains($e->getMessage(), $contains), $what . ' — wrong reason: ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('FAILED, not refused: ' . $what);
}
/**
 * The scenarios every domain must pass, on the same action:
 * nothing without a preview; not with a wrong, foreign, cancelled or expired confirmation, a changed request or a changed
 * promise; once with the right one; never twice. [$world] is everything persistent the domain owns.
 */
function gDomain(PDO $db, string $name, array $post, callable $call, callable $live, callable $world, callable $callAsOther): array
{
    $before = $live();
    $all = $world();
    $preview = m1gPreview($post, $call);
    g($preview['changes'] !== [] && $preview['token'] !== null, "$name: the preview lists the change");
    g($live() === $before && $world() === $all, "$name: the preview wrote nothing");
    $good = m1gFields($post, $preview);
    $try = static function (array $fields) use ($call): void { $_POST = $fields; $call($fields); };
    gNo(fn () => $try(['m4_token' => str_repeat('d', 48)] + $good), 'غير معروفة', "$name: unknown confirmation");
    gNo(fn () => $try(['m4_confirmed' => ''] + $good), 'علامة التأكيد', "$name: unchecked box");
    gNo(fn () => $try(['m4_promise' => str_repeat('a', 64)] + $good), 'المعاينة', "$name: a promise the owner did not see");
    gNo(function () use ($good, $callAsOther): void { $_POST = $good; $callAsOther($good); }, '', "$name: another account");
    g($live() === $before && $world() === $all, "$name: refused confirmations left nothing behind");
    $_POST = $good;
    g(str_contains(m1PublishCancel($db, ['id' => 1], $preview['token']), 'أُلغيت'), "$name: cancelled from another tab");
    gNo(fn () => $try($good), 'أُلغيت', "$name: a cancelled confirmation");
    $preview = m1gPreview($post, $call);
    $db->prepare('UPDATE m4_preview_confirmations SET expires_at = 1 WHERE token_hash = ?')->execute([hash('sha256', $preview['token'])]);
    gNo(fn () => $try(m1gFields($post, $preview)), 'انتهت', "$name: an expired confirmation");
    g($live() === $before && $world() === $all, "$name: still nothing changed");
    // A failure after the domain's own write, inside the same transaction: everything is taken back, the confirmation included.
    $preview = m1gPreview($post, $call);
    $good = m1gFields($post, $preview);
    gBreakAfterWrite($db, $preview['token']);
    gNo(fn () => $try($good), 'synthetic late failure', "$name: a failure after the write");
    g($live() === $before && $world() === $all, "$name: a late failure left no partial write");
    $db->exec('DROP TRIGGER g_late');
    // The owner reads the preview before confirming: the clock moves between the two, and that alone changes nothing they saw.
    for ($shown = time(); time() < $shown + 2;) usleep(50000);
    $try($good);
    $after = $live();
    g($after !== $before, "$name: the confirmed run changed what readers get");
    gNo(fn () => $try($good), '', "$name: a confirmation works once");
    g($live() === $after, "$name: the replay changed nothing");
    ob_start();
    m1PublishView($preview);
    $html = (string) ob_get_clean();
    g(str_contains($html, $preview['token']) && str_contains($html, 'm4_publish_cancel') && substr_count($html, '<form') === 2, "$name: the page offers confirm and cancel");
    return $preview;
}
