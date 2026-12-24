<?php
declare(strict_types=1);

require_once __DIR__ . '/ops.php';

/* M7: what the cron workers tell the monitoring pages. A failure in here is only logged: it never changes what the worker did or how it ends. */

function opsWorkerQuietly(callable $do): void
{
    if (!opsEnabled()) return;
    try { $do(); } catch (Throwable $failure) { error_log('Madar monitoring: ' . $failure::class . ' at ' . basename($failure->getFile()) . ':' . $failure->getLine()); }
}

function opsWorkerStart(PDO $db, string $worker): void { opsWorkerQuietly(static fn () => opsBeatStart($db, $worker)); }

function opsWorkerEnd(PDO $db, string $worker, bool $ok): void { opsWorkerQuietly(static fn () => opsBeatEnd($db, $worker, $ok)); }

/** The checks that are due. Two turns never check at once: a turn that finds the other one still at it leaves. */
function opsWorkerChecks(PDO $db): void
{
    opsWorkerQuietly(static function () use ($db): void {
        foreach (['cloud-admin', 'media-admin', 'academy-errors', 'academy-media', 'academy-media-variants', 'library-sync', 'quran-resources', 'publication-admin', 'news-campaigns', 'releases', 'fiqh-admin', 'ops-health', 'ops-deploys', 'ops-inbox'] as $file) require_once __DIR__ . "/$file.php";
        $lock = @fopen(storage() . '/ops-checks.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) return;
        try { opsHealthTick($db); opsDeployTick($db); opsInboxTick($db); } finally { flock($lock, LOCK_UN); fclose($lock); }
    });
}
