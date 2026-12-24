import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/auth/account_auth.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../application/account_name.dart';
import '../application/account_sync.dart';
import 'account_email_form.dart';

void _say(BuildContext context, String message) => ScaffoldMessenger.of(context)
  ..clearSnackBars()
  ..showSnackBar(SnackBar(content: Text(message)));

/// The user's name and the account copy, in Settings under their account.
class AccountRows extends ConsumerWidget {
  const AccountRows({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (ref.watch(syncServerProvider) == null) return const SizedBox.shrink();
    if (ref.watch(signedInUserProvider)?.confirmed == false) {
      return const _ConfirmEmailRow();
    }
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

/// Shown until the address of a new account is confirmed.
class _ConfirmEmailRow extends ConsumerStatefulWidget {
  const _ConfirmEmailRow();

  @override
  ConsumerState<_ConfirmEmailRow> createState() => _ConfirmEmailRowState();
}

class _ConfirmEmailRowState extends ConsumerState<_ConfirmEmailRow> {
  bool _working = false;

  /// Runs [action] and says what it returns, if anything.
  Future<void> _run(Future<String?> Function(AccountAuth auth) action) async {
    final auth = ref.read(accountAuthProvider);
    if (_working || auth == null) return;
    final l10n = context.l10n;
    setState(() => _working = true);
    String? message;
    try {
      message = await action(auth);
    } on Object catch (error) {
      message = accountProblemText(l10n, error);
    }
    if (!mounted) return;
    setState(() => _working = false);
    if (message != null) _say(context, message);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    return Column(
      key: const Key('account-confirm'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        ListTile(
          leading: const MadarRowIcon(Icons.mark_email_unread_outlined),
          title: Text(l10n.accountConfirmTitle),
          subtitle: Text(l10n.accountConfirmBody),
        ),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: AppSpacing.lg),
          child: Wrap(
            spacing: AppSpacing.sm,
            children: [
              FilledButton.tonal(
                key: const Key('account-confirm-done'),
                onPressed: _working
                    ? null
                    : () => unawaited(
                        _run((auth) async {
                          await auth.refresh();
                          return auth.currentUser?.confirmed ?? true
                              ? null
                              : l10n.accountNotConfirmed;
                        }),
                      ),
                child: Text(l10n.accountConfirmDone),
              ),
              TextButton(
                key: const Key('account-confirm-again'),
                onPressed: _working
                    ? null
                    : () => unawaited(
                        _run((auth) async {
                          await auth.sendConfirmation(language: language);
                          return l10n.accountConfirmSent;
                        }),
                      ),
                child: Text(l10n.accountConfirmAgain),
              ),
            ],
          ),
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
    final auth = ref.read(accountAuthProvider);
    final hasPassword = auth?.currentUser?.hasPassword ?? false;
    final answer = await showDialog<({String? password})>(
      context: context,
      builder: (_) => _DeleteDialog(hasPassword: hasPassword),
    );
    if (answer == null || auth == null || !mounted) return;
    setState(() => _working = true);
    String? message;
    try {
      if (await auth.confirmIdentity(password: answer.password)) {
        message = l10n.accountDeleteFailed;
        await ref.read(accountSyncProvider.notifier).deleteAccount();
        message = l10n.accountDeleteDone;
      }
    } on Object catch (error) {
      message ??= accountProblemText(l10n, error);
    }
    // This row goes away with the account, so the page speaks for it.
    if (message != null) {
      messenger.showSnackBar(SnackBar(content: Text(message)));
    }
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

/// Says what deleting means. An account with a password asks for it here;
/// one from Google is asked by Google afterwards.
class _DeleteDialog extends StatefulWidget {
  const _DeleteDialog({required this.hasPassword});

  final bool hasPassword;

  @override
  State<_DeleteDialog> createState() => _DeleteDialogState();
}

class _DeleteDialogState extends State<_DeleteDialog> {
  final _password = TextEditingController();

  @override
  void dispose() {
    _password.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final colors = Theme.of(context).colorScheme;
    return AlertDialog(
      title: Text(l10n.accountDeleteTitle),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(l10n.accountDeleteBody),
          const SizedBox(height: AppSpacing.md),
          Text(
            widget.hasPassword
                ? l10n.accountDeletePassword
                : l10n.accountDeleteGoogle,
          ),
          if (widget.hasPassword)
            TextField(
              key: const Key('account-delete-password'),
              controller: _password,
              obscureText: true,
              enableSuggestions: false,
              autocorrect: false,
              textDirection: TextDirection.ltr,
              autofillHints: const [AutofillHints.password],
              decoration: InputDecoration(labelText: l10n.accountPassword),
              onChanged: (_) => setState(() {}),
            ),
        ],
      ),
      scrollable: true,
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: Text(l10n.accountCancel),
        ),
        FilledButton(
          key: const Key('account-delete-confirm'),
          style: FilledButton.styleFrom(
            backgroundColor: colors.error,
            foregroundColor: colors.onError,
          ),
          onPressed: widget.hasPassword && _password.text.isEmpty
              ? null
              : () => Navigator.pop(context, (
                  password: widget.hasPassword ? _password.text : null,
                )),
          child: Text(l10n.accountDeleteConfirm),
        ),
      ],
    );
  }
}
