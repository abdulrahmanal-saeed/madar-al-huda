import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/auth/account_auth.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../account/application/account_sync.dart';
import '../../account/presentation/account_rows.dart';

class SettingsAccount extends ConsumerStatefulWidget {
  const SettingsAccount({super.key});

  @override
  ConsumerState<SettingsAccount> createState() => _SettingsAccountState();
}

class _SettingsAccountState extends ConsumerState<SettingsAccount> {
  bool _working = false;

  Future<void> _run(Future<void> Function() action, String error) async {
    if (_working) return;
    setState(() => _working = true);
    try {
      await action();
    } catch (_) {
      if (mounted) _showError(error);
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  void _showError(String message) {
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final auth = ref.watch(accountAuthProvider);
    final user = ref.watch(signedInUserProvider);

    if (auth != null && user != null) {
      return Column(
        children: [
          ListTile(
            leading: const MadarRowIcon(Icons.account_circle_outlined),
            title: Text(
              user.hasPassword
                  ? l10n.accountEmailAccount
                  : l10n.settingsGoogleAccount,
            ),
            subtitle: switch (user.email) {
              final email? => Text(email, textDirection: TextDirection.ltr),
              null => null,
            },
          ),
          const AccountRows(),
          if (ref.watch(syncServerProvider) == null)
            const _DeleteAccountTile()
          else
            const DeleteAccountRow(),
          ListTile(
            leading: const MadarRowIcon(Icons.logout),
            title: Text(l10n.settingsGoogleSignOut),
            enabled: !_working,
            onTap: () => _run(auth.signOut, l10n.settingsGoogleSignOutError),
          ),
        ],
      );
    }

    return Column(
      children: [
        ListTile(
          leading: const MadarRowIcon(Icons.person_outline),
          title: Text(l10n.settingsGuestMode),
          subtitle: Text(l10n.settingsGuestModeBody),
        ),
        if (auth != null) ...[
          ListTile(
            leading: const MadarRowIcon(Icons.login),
            title: Text(l10n.settingsGoogleSignIn),
            enabled: !_working,
            onTap: () =>
                _run(auth.signInWithGoogle, l10n.settingsGoogleSignInError),
          ),
          ListTile(
            key: const Key('settings-email-sign-in'),
            leading: const MadarRowIcon(Icons.alternate_email),
            title: Text(l10n.accountEmailSignIn),
            enabled: !_working,
            onTap: () => unawaited(context.push(AppRoutes.accountEmail)),
          ),
        ],
      ],
    );
  }
}

/// The request page, for a build that cannot delete the account itself.
class _DeleteAccountTile extends StatelessWidget {
  const _DeleteAccountTile();

  @override
  Widget build(BuildContext context) {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    return ListTile(
      key: const ValueKey('request-account-deletion'),
      leading: const MadarRowIcon(Icons.person_remove_outlined),
      title: Text(ar ? 'طلب حذف الحساب والبيانات' : 'Request account deletion'),
      onTap: () async {
        final uri = Uri(
          scheme: 'https',
          host: 'quran.abdulrahmanalsaeed.com',
          path: '/privacy/',
          fragment: 'request',
        );
        await launchUrl(uri, mode: LaunchMode.externalApplication);
      },
    );
  }
}
