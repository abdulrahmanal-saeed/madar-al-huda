import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/auth/google_account.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../application/account_name.dart';
import '../application/account_sync.dart';

void _say(BuildContext context, String message) =>
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));

/// The user's name and the account copy, in Settings under their account.
class AccountRows extends ConsumerWidget {
  const AccountRows({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (ref.watch(syncServerProvider) == null) return const SizedBox.shrink();
    final l10n = context.l10n;
    final sync = ref.watch(accountSyncProvider);
    final on = sync.onFor(ref.watch(signedInUserProvider)?.id);
    final name = ref.watch(accountNameProvider);
    final controller = ref.read(accountSyncProvider.notifier);

    if (!on) {
      return ListTile(
        key: const Key('account-backup-off'),
        leading: const MadarRowIcon(Icons.cloud_off_outlined),
        title: Text(l10n.accountSyncOff),
        subtitle: Text(l10n.accountSyncOffHint),
        onTap: () => unawaited(context.push(AppRoutes.accountBackup)),
      );
    }
    final last = sync.lastSync?.toLocal();
    return Column(
      children: [
        ListTile(
          key: const Key('account-name'),
          leading: const MadarRowIcon(Icons.badge_outlined),
          title: Text(name ?? l10n.accountNameTitle),
          subtitle: Text(l10n.accountNameHint),
          trailing: const Icon(Icons.edit_outlined, size: 20),
          onTap: () async {
            final next = await showDialog<String>(
              context: context,
              builder: (_) => _NameDialog(name: name ?? ''),
            );
            if (next == null) return;
            await ref.read(accountNameProvider.notifier).save(next);
            unawaited(controller.syncNow());
          },
        ),
        ListTile(
          key: const Key('account-backup-on'),
          leading: const MadarRowIcon(Icons.cloud_done_outlined),
          title: Text(l10n.accountSyncOn),
          subtitle: Text(
            sync.running
                ? l10n.accountSyncRunning
                : sync.failed
                ? l10n.accountSyncFailed
                : last == null
                ? l10n.accountSyncNever
                : l10n.accountSyncLast(
                    localizedDigits(
                      DateFormat.MMMEd(l10n.localeName).add_jm().format(last),
                      l10n.localeName,
                    ),
                  ),
          ),
          trailing: TextButton(
            key: const Key('account-sync-now'),
            onPressed: sync.running
                ? null
                : () => unawaited(controller.syncNow()),
            child: Text(l10n.accountSyncNow),
          ),
        ),
        SwitchListTile(
          key: const Key('account-excuse'),
          secondary: const MadarRowIcon(Icons.event_busy_outlined),
          title: Text(l10n.accountBackupExcuse),
          subtitle: Text(l10n.accountBackupExcuseHint),
          value: sync.excuse,
          onChanged: (value) async {
            try {
              await controller.keepExcuses(on: value);
            } on Object {
              if (context.mounted) _say(context, l10n.accountExcuseFailed);
            }
          },
        ),
        ListTile(
          key: const Key('account-backup-stop'),
          leading: const MadarRowIcon(Icons.cloud_off_outlined),
          title: Text(l10n.accountSyncStop),
          subtitle: Text(l10n.accountSyncStopHint),
          onTap: () => unawaited(controller.turnOff()),
        ),
      ],
    );
  }
}

class _NameDialog extends StatefulWidget {
  const _NameDialog({required this.name});

  final String name;

  @override
  State<_NameDialog> createState() => _NameDialogState();
}

class _NameDialogState extends State<_NameDialog> {
  late final _name = TextEditingController(text: widget.name);

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    return AlertDialog(
      title: Text(l10n.accountNameTitle),
      scrollable: true,
      content: TextField(
        key: const Key('account-name-field'),
        controller: _name,
        maxLength: AccountName.maxLength,
        decoration: InputDecoration(helperText: l10n.accountNameHint),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: Text(l10n.accountCancel),
        ),
        FilledButton(
          onPressed: () => Navigator.pop(context, _name.text),
          child: Text(l10n.accountNameSave),
        ),
      ],
    );
  }
}

/// Deletes the account and everything it holds, after saying what that means.
class DeleteAccountRow extends ConsumerStatefulWidget {
  const DeleteAccountRow({super.key});

  @override
  ConsumerState<DeleteAccountRow> createState() => _DeleteAccountRowState();
}

class _DeleteAccountRowState extends ConsumerState<DeleteAccountRow> {
  bool _working = false;

  Future<void> _delete() async {
    final l10n = context.l10n;
    final messenger = ScaffoldMessenger.of(context);
    final sure = await showDialog<bool>(
      context: context,
      builder: (context) {
        final colors = Theme.of(context).colorScheme;
        return AlertDialog(
          title: Text(l10n.accountDeleteTitle),
          content: Text(l10n.accountDeleteBody),
          scrollable: true,
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: Text(l10n.accountCancel),
            ),
            FilledButton(
              key: const Key('account-delete-confirm'),
              style: FilledButton.styleFrom(
                backgroundColor: colors.error,
                foregroundColor: colors.onError,
              ),
              onPressed: () => Navigator.pop(context, true),
              child: Text(l10n.accountDeleteConfirm),
            ),
          ],
        );
      },
    );
    if (sure != true || !mounted) return;
    setState(() => _working = true);
    var done = false;
    try {
      await ref.read(accountSyncProvider.notifier).deleteAccount();
      done = true;
    } on Object {
      // Said below.
    }
    // This row goes away with the account, so the page speaks for it.
    messenger.showSnackBar(
      SnackBar(
        content: Text(done ? l10n.accountDeleteDone : l10n.accountDeleteFailed),
      ),
    );
    if (mounted) setState(() => _working = false);
  }

  @override
  Widget build(BuildContext context) => ListTile(
    key: const ValueKey('delete-account'),
    leading: const MadarRowIcon(Icons.person_remove_outlined),
    title: Text(context.l10n.accountDelete),
    enabled: !_working,
    trailing: _working
        ? const SizedBox.square(
            dimension: AppSpacing.xl,
            child: CircularProgressIndicator(strokeWidth: 2),
          )
        : null,
    onTap: _delete,
  );
}
