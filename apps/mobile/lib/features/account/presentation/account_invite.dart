import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/auth/google_account.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/storage/storage_providers.dart';
import '../../../core/theme/app_tokens.dart';
import '../application/account_sync.dart';

final accountInviteProvider = NotifierProvider<AccountInviteDismissed, bool>(
  AccountInviteDismissed.new,
);

/// Whether the invitation was closed. It is not shown again after that.
class AccountInviteDismissed extends Notifier<bool> {
  static const key = 'account.inviteClosed.v1';

  @override
  bool build() => ref.watch(keyValueStoreProvider).getBool(key) ?? false;

  Future<void> close() async {
    state = true;
    await ref.read(keyValueStoreProvider).setBool(key, value: true);
  }
}

/// Offers to keep progress in an account, to those who do not yet. Closing it
/// once is final; Settings always has the choice.
class AccountInvite extends ConsumerWidget {
  const AccountInvite({super.key});

  Future<void> _accept(BuildContext context, WidgetRef ref) async {
    if (ref.read(signedInUserProvider) != null) {
      await context.push(AppRoutes.accountBackup);
      return;
    }
    final l10n = context.l10n;
    final messenger = ScaffoldMessenger.of(context);
    var opened = false;
    try {
      opened = await signInWithGoogle(ref.read(googleAuthProvider)!);
    } on Object {
      // Said below.
    }
    if (!opened) {
      messenger.showSnackBar(
        SnackBar(content: Text(l10n.settingsGoogleSignInError)),
      );
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(signedInUserProvider);
    final sync = ref.watch(accountSyncProvider);
    if (ref.watch(syncServerProvider) == null ||
        ref.watch(accountInviteProvider) ||
        (user != null && sync.answered(user.id))) {
      return const SizedBox.shrink();
    }
    final l10n = context.l10n;
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.lg),
      child: Card(
        key: const Key('account-invite'),
        margin: EdgeInsets.zero,
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.lg),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(l10n.accountInviteTitle, style: theme.textTheme.titleMedium),
              const SizedBox(height: AppSpacing.xs),
              Text(l10n.accountInviteBody, style: theme.textTheme.bodyMedium),
              const SizedBox(height: AppSpacing.sm),
              Wrap(
                spacing: AppSpacing.sm,
                children: [
                  FilledButton.tonal(
                    key: const Key('account-invite-accept'),
                    onPressed: () => unawaited(_accept(context, ref)),
                    child: Text(
                      user == null
                          ? l10n.settingsGoogleSignIn
                          : l10n.accountBackupAgree,
                    ),
                  ),
                  TextButton(
                    key: const Key('account-invite-close'),
                    onPressed: () => unawaited(
                      ref.read(accountInviteProvider.notifier).close(),
                    ),
                    child: Text(l10n.accountBackupLater),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}
