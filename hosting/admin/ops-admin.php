<?php
declare(strict_types=1);

require_once __DIR__ . '/ops-health-view.php';
require_once __DIR__ . '/ops-recovery-view.php';
require_once __DIR__ . '/ops-deploys-view.php';
require_once __DIR__ . '/ops-inbox-view.php';
require_once __DIR__ . '/app-errors-view.php';

/* M7: one door for the monitoring pages: which exist, what each does with a posted action, and which view it draws. */

/** The pages and their titles; empty while M7 is off. */
function opsPages(): array { return opsEnabled() ? OPS_PAGES : []; }

function opsHandles(string $action): bool { return str_starts_with($action, 'ops_'); }

/** @return array{notice: string, to: string} */
function opsAction(PDO $db, array $user, string $action, string $section): array
{
    if (!opsEnabled()) throw new InvalidArgumentException(m2L('المراقبة غير مفعّلة على هذا الخادم.', 'Monitoring is not turned on on this server.'));
    opsTables($db);
    if (opsHealthHandles($action)) return ['notice' => opsHealthAction($db, $user, $action), 'to' => opsLink('ops_health')];
    if (in_array($action, OPS_RECOVERY_ACTIONS, true)) return ['notice' => opsRecoveryAction($db, $user, $action), 'to' => opsLink('ops_recovery') . '#drill'];
    if (in_array($action, OPS_DEPLOY_ACTIONS, true)) return ['notice' => opsDeployAction($db, $user, $action), 'to' => opsLink('ops_deploys') . ($action === 'ops_play_save' ? '#play' : '')];
    if (in_array($action, OPS_INBOX_ACTIONS, true)) return opsInboxAction($db, $user, $action);
    if (in_array($action, APP_ERROR_ACTIONS, true)) return appErrorAction($db, $user, $action);
    throw new InvalidArgumentException(m2L('الإجراء غير متاح.', 'This action is not available.'));
}

function opsView(PDO $db, array $user, string $section): void
{
    match ($section) { 'ops_health' => opsHealthView($db, $user), 'ops_recovery' => opsRecoveryView($db, $user), 'ops_deploys' => opsDeploysView($db, $user), 'ops_inbox' => opsInboxView($db, $user), 'app_errors' => appErrorsView($db, $user) };
}
