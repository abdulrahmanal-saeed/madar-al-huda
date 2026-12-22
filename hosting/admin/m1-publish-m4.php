<?php
declare(strict_types=1);

/*
 * M4-09: one gate for every dashboard action that can change what readers see in the domains that had no M4-PRE
 * preview (fiqh, hadith, tafsir, relationships, the shared review queue, lesson attachments, content notifications).
 *
 * The gate does not decide whether an action is allowed: the original handler still does that, unchanged. It
 *   1. runs the real handler inside one transaction, reading the reader-visible set before and after;
 *   2. nothing readers see changed  -> commits it (a private draft, an approval, a no-op);
 *      something would change       -> rolls everything back and hands the owner a before/after with a single-use
 *                                      confirmation (M1PublishPreview), so a caller without one simply cannot write;
 *   3. with a confirmation, runs it again: the confirmation is checked against the current state and used up inside the
 *      writing transaction, before any write, and the real result must equal the one that was shown. Otherwise all of
 *      it is rolled back.
 * Whether an action is live is therefore read from its effect, never from its name, its form or the browser.
 */

require_once __DIR__ . '/m4-preview.php';
require_once __DIR__ . '/nested-tx.php';

const M1_PUBLISH_FIELDS = ['m4_token', 'm4_promise', 'm4_confirmed'];
const M1_PUBLISH_DETAIL_ITEMS = 12;

/** Not a RuntimeException on purpose: handlers that turn storage errors into messages must let it through. */
final class M1PublishPreview extends Exception
{
    public function __construct(public readonly array $preview)
    {
        parent::__construct('هذا الإجراء يغيّر ما يراه المستخدمون. راجع المعاينة وأكّدها أولًا. لم يتغير شيء.');
    }
}

/** Carries the result of a trial out of its transaction, which is always rolled back. */
final class M1PublishTrial extends Exception
{
    public function __construct(public readonly array $result) { parent::__construct('trial'); }
}

/** @internal The gate's own state: null outside it, otherwise what the running handler is part of. */
function &m1PublishState(): ?array
{
    static $state = null;
    return $state;
}

/** True only while the gate itself is running the handler. Nothing in a request can set it. */
function m1PublishActive(?string $domain = null): bool
{
    $state = m1PublishState();
    return $state !== null && ($domain === null || $state['domain'] === $domain);
}

/** True while the handler runs only to be looked at: files outside the database must not be touched. */
function m1PublishIsTrial(): bool
{
    return (m1PublishState()['trial'] ?? false) === true;
}

/** Extra facts of the running trial (the temporary folders of a tafsir trial). */
function m1PublishContext(string $key): mixed
{
    return m1PublishState()['context'][$key] ?? null;
}

/** Runs [$work] marked as part of the gate. */
function m1PublishWithin(string $domain, bool $trial, array $context, callable $work): mixed
{
    $state = &m1PublishState();
    if ($state !== null) throw new LogicException('Nested publication gate');
    $state = ['domain' => $domain, 'trial' => $trial, 'context' => $context];
    try {
        return $work();
    } finally {
        $state = null;
    }
}

function m1PublishHash(mixed $value): string
{
    return hash('sha256', m4PreviewCanonical($value));
}

/** The request the owner made, without the parts that belong to the gate or the session. */
function m1PublishRequest(array $post): array
{
    return array_diff_key($post, array_flip(['csrf', ...M1_PUBLISH_FIELDS]));
}

/**
 * [$spec]:
 *   domain, action (publish|withdraw|rollback|bulk), renderer, name (the dashboard action), subject (what it acts on);
 *   request  the canonical request;          live(PDO)    reader-visible set: key => ['label' =>, 'hash' =>, ...];
 *   inputs(PDO)  identities of the records acted on (revision, event and creation time, so a cancelled draft that is
 *                typed again is a different one);
 *   work(PDO)    the original handler;       tx(PDO, fn)  the transaction opener the handler's own code nests in;
 *   optional: always (preview even when nothing visible changes), detail(PDO, key) the reader's body of one entry,
 *   visual(before, after) a change of what the screen looks like, prepare(PDO) migrations that open transactions of
 *   their own, clear(PDO) process caches, trial(fn) wraps a trial (temporary folders), files() paths to put back when a
 *   confirmed run fails, verify(PDO) a last check of what is outside the database.
 */
function m1PublishRun(PDO $db, array $user, array $spec, ?array $post = null): mixed
{
    $post ??= $_POST;
    $token = $post['m4_token'] ?? '';
    if (!is_string($token)) throw new InvalidArgumentException('قيمة الحقل غير صالحة.');
    if (isset($spec['prepare'])) ($spec['prepare'])($db);
    m4PreviewMigrate($db);
    if ($token !== '') return m1PublishConfirm($db, $user, $spec, $post, $token);
    $trial = m1PublishTrial($db, $spec, empty($spec['always']));
    if (!$trial['rolledBack']) return $trial['outcome'];
    throw new M1PublishPreview(m1PublishPreviewFrom($db, $user, $spec, $trial));
}

/** The preview itself, for a page that already has a preview step of its own (the hadith release). Changes nothing. */
function m1PublishPrepare(PDO $db, array $user, array $spec): array
{
    if (isset($spec['prepare'])) ($spec['prepare'])($db);
    m4PreviewMigrate($db);
    return m1PublishPreviewFrom($db, $user, $spec, m1PublishTrial($db, $spec, false));
}

/** Runs the handler and reports; commits only when [$commitUnchanged] and nothing readers see moved. */
function m1PublishTrial(PDO $db, array $spec, bool $commitUnchanged): array
{
    $session = $_SESSION ?? null;
    $run = static function (array $context) use ($db, $spec, $commitUnchanged): array {
        return m1PublishWithin($spec['domain'], true, $context, static function () use ($db, $spec, $commitUnchanged): array {
            try {
                return ($spec['tx'])($db, static function () use ($db, $spec, $commitUnchanged): array {
                    $before = ($spec['live'])($db);
                    $inputs = isset($spec['inputs']) ? ($spec['inputs'])($db) : null;
                    $outcome = ($spec['work'])($db);
                    if (isset($spec['clear'])) ($spec['clear'])($db);
                    $after = ($spec['live'])($db);
                    $changes = m1PublishChanges($before, $after);
                    if ($commitUnchanged && $changes === []) return ['rolledBack' => false, 'outcome' => $outcome];
                    $detail = [];
                    if (isset($spec['detail'])) {
                        foreach (array_slice(array_keys($changes), 0, M1_PUBLISH_DETAIL_ITEMS) as $key) $detail[$key] = isset($after[$key]) ? ($spec['detail'])($db, $key) : null;
                    }
                    throw new M1PublishTrial(['rolledBack' => true, 'outcome' => $outcome, 'before' => $before, 'after' => $after, 'inputs' => $inputs, 'changes' => $changes, 'detail' => $detail]);
                });
            } catch (M1PublishTrial $trial) {
                return $trial->result;
            }
        });
    };
    $done = false;
    try {
        $result = isset($spec['trial']) ? ($spec['trial'])($db, $run) : $run([]);
        $done = !$result['rolledBack'];
    } finally {
        if (isset($spec['clear'])) ($spec['clear'])($db);
        if (!$done && $session !== null) $_SESSION = $session;   // a trial does not use up the session's own previews
    }
    if ($done || !isset($spec['detail'])) return $result;
    foreach ($result['detail'] as $key => $after) {
        $result['detail'][$key] = ['before' => isset($result['before'][$key]) ? ($spec['detail'])($db, $key) : null, 'after' => $after];
    }
    return $result;
}

/** @return array<string, array{label: string, before: ?array, after: ?array, change: string}> */
function m1PublishChanges(array $before, array $after): array
{
    $out = [];
    foreach (array_keys($before + $after) as $key) {
        $was = $before[$key] ?? null;
        $will = $after[$key] ?? null;
        if (($was['hash'] ?? null) === ($will['hash'] ?? null)) continue;
        $out[$key] = ['label' => (string) ($will['label'] ?? $was['label'] ?? $key), 'before' => $was, 'after' => $will,
            'change' => $was === null ? 'starts' : ($will === null ? 'stops' : 'changes')];
    }
    ksort($out);
    return $out;
}

/** What readers get, reduced to keys and hashes: the promise a confirmation carries. */
function m1PublishPromise(array $live): string
{
    $set = array_map(static fn (array $entry): string => (string) $entry['hash'], $live);
    ksort($set);
    return m1PublishHash($set);
}

function m1PublishSubject(array $spec): string
{
    return $spec['name'] . ':' . substr(m1PublishHash($spec['subject']), 0, 32);
}

function m1PublishParts(array $spec, mixed $inputs, array $before, string $promise, bool $visual): array
{
    return [
        'revision' => m1PublishHash([$spec['name'], $spec['request'], $inputs]),
        'assets' => null,   // files a domain serves are part of its live set (hashes), so they are bound by liveBase and the promise
        'dependencies' => ['promise' => $promise],
        'liveBase' => m1PublishPromise($before),
        'renderer' => ['visualChange' => $visual] + m4PreviewRendererDescriptor($spec['renderer']),
        'audience' => ['readers' => $spec['audience'] ?? 'all-shipped-readers'],
        'schedule' => null,
    ];
}

function m1PublishActor(array $user): string
{
    return 'user:' . (int) ($user['id'] ?? 0);
}

function m1PublishPreviewFrom(PDO $db, array $user, array $spec, array $trial): array
{
    $visual = isset($spec['visual']) && ($spec['visual'])($trial['before'], $trial['after']) === true;
    $promise = m1PublishPromise($trial['after']);
    $parts = m1PublishParts($spec, $trial['inputs'], $trial['before'], $promise, $visual);
    $publication = m4PreviewVerdict($db, m1PublishActor($user), $spec['domain'], m1PublishSubject($spec), $spec['action'], $parts);
    $issued = $publication['allowed'] ? m4PreviewIssue($db, m1PublishActor($user), $spec['domain'], m1PublishSubject($spec), $spec['action'], $parts) : null;
    $counts = array_count_values(array_column($trial['changes'], 'change')) + ['starts' => 0, 'stops' => 0, 'changes' => 0];
    return ['name' => $spec['name'], 'domain' => $spec['domain'], 'action' => $spec['action'], 'request' => $spec['form'] ?? [], 'changes' => $trial['changes'], 'counts' => $counts,
        'detail' => $trial['detail'], 'outcome' => is_string($trial['outcome']) ? $trial['outcome'] : '', 'publication' => $publication,
        'token' => $issued['token'] ?? null, 'expiresAt' => $issued['expiresAt'] ?? null, 'promise' => $promise];
}

function m1PublishConfirm(PDO $db, array $user, array $spec, array $post, string $token): mixed
{
    if (($post['m4_confirmed'] ?? '') !== 'yes') throw new InvalidArgumentException('ضع علامة التأكيد بعد مراجعة المعاينة.');
    $promise = $post['m4_promise'] ?? '';
    if (!is_string($promise) || preg_match('/^[a-f0-9]{64}$/D', $promise) !== 1) throw new InvalidArgumentException('المعاينة مفقودة. اعرض المعاينة وأكّدها أولًا.');
    $session = $_SESSION ?? null;
    $files = [];
    foreach (isset($spec['files']) ? ($spec['files'])($db) : [] as $path) $files[$path] = is_file($path) ? (string) file_get_contents($path) : null;
    try {
        $outcome = m1PublishWithin($spec['domain'], false, [], static fn (): mixed => ($spec['tx'])($db, static function () use ($db, $user, $spec, $token, $promise): array {
            $before = ($spec['live'])($db);
            $inputs = isset($spec['inputs']) ? ($spec['inputs'])($db) : null;
            // Whether it is a visual change is known only after the work ran, so the confirmation says which one it was given for
            // and the result must agree with it below. A visual one also needs its layout proof, asked for again here.
            $visual = isset($spec['visual']) && m4PreviewBoundTo($db, $token, $spec['domain'], m1PublishSubject($spec), $spec['action'], m1PublishParts($spec, $inputs, $before, $promise, true));
            m4PreviewConsume($db, m1PublishActor($user), $token, $spec['domain'], m1PublishSubject($spec), $spec['action'], m1PublishParts($spec, $inputs, $before, $promise, $visual));
            $outcome = ($spec['work'])($db);
            if (isset($spec['clear'])) ($spec['clear'])($db);
            $after = ($spec['live'])($db);
            if (!hash_equals($promise, m1PublishPromise($after)) || (isset($spec['visual']) && (($spec['visual'])($before, $after) === true) !== $visual)) {
                throw new InvalidArgumentException('النتيجة الفعلية لا تطابق المعاينة، فأُلغي التغيير كله ولم يتغير شيء. اعرض المعاينة من جديد.');
            }
            if (isset($spec['verify'])) ($spec['verify'])($db);
            m4PreviewRevokeSubject($db, $spec['domain'], m1PublishSubject($spec));
            return ['outcome' => $outcome];
        }));
        return $outcome['outcome'];
    } catch (Throwable $error) {
        foreach ($files as $path => $contents) m1PublishRestoreFile($path, $contents);
        if ($session !== null) $_SESSION = $session;
        throw $error;
    } finally {
        if (isset($spec['clear'])) ($spec['clear'])($db);
    }
}

/** Puts one served file back exactly as it was (or away, when there was none), atomically. */
function m1PublishRestoreFile(string $path, ?string $contents): void
{
    if ($contents === null) { if (is_file($path)) @unlink($path); return; }
    if (is_file($path) && file_get_contents($path) === $contents) return;
    $staging = $path . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($staging, $contents) === false || !@rename($staging, $path)) {
        @unlink($staging);
        error_log('Madar publish gate: a served file could not be restored: ' . basename($path));
        return;
    }
    @chmod($path, 0644);
}

/** The owner pressed cancel: the confirmation dies and nothing else happens. */
function m1PublishCancel(PDO $db, array $user, string $token): string
{
    return m4PreviewRevoke($db, m1PublishActor($user), $token)
        ? 'أُلغيت المعاينة. لم يتغير شيء.' : 'المعاينة غير متاحة أو استُخدمت من قبل. لم يتغير شيء.';
}

require_once __DIR__ . '/m1-publish-specs.php';
