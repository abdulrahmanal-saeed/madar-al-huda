import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/auth/account_auth.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../application/account_sync.dart';

final privacyPolicyUri = Uri.https('quran.abdulrahmanalsaeed.com', '/privacy/');

final _usedByAnotherProvider = FutureProvider.autoDispose<bool>((ref) {
  ref.watch(signedInUserProvider);
  return ref.read(accountSyncProvider.notifier).usedByAnother();
}, retry: (_, _) => null);

/// Asks before anything is uploaded, and says exactly what would be.
class AccountBackupScreen extends ConsumerStatefulWidget {
  const AccountBackupScreen({super.key});

  @override
  ConsumerState<AccountBackupScreen> createState() =>
      _AccountBackupScreenState();
}

class _AccountBackupScreenState extends ConsumerState<AccountBackupScreen> {
  bool _excuse = false;

  void _answer({required bool agree}) {
    final sync = ref.read(accountSyncProvider.notifier);
    unawaited(agree ? sync.turnOn(excuse: _excuse) : sync.turnOff());
    Navigator.of(context).pop();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final user = ref.watch(signedInUserProvider);
    final another = ref.watch(_usedByAnotherProvider).value ?? false;
    final muted = theme.textTheme.bodyMedium?.copyWith(
      color: theme.colorScheme.onSurfaceVariant,
      height: 1.6,
    );
    return Scaffold(
      appBar: AppBar(title: Text(l10n.accountBackupTitle)),
      body: SafeArea(
        child: ResponsiveContent(
          child: Column(
            children: [
              Expanded(
                child: ListView(
                  padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
                  children: [
                    Text(
                      l10n.accountBackupBody,
                      style: theme.textTheme.bodyLarge?.copyWith(height: 1.6),
                    ),
                    if (user?.email case final email?) ...[
                      const SizedBox(height: AppSpacing.sm),
                      Text(
                        email,
                        textDirection: TextDirection.ltr,
                        style: muted,
                      ),
                    ],
                    if (another) ...[
                      const SizedBox(height: AppSpacing.lg),
                      Card(
                        key: const Key('backup-other-account'),
                        margin: EdgeInsets.zero,
                        color: theme.colorScheme.tertiaryContainer,
                        child: Padding(
                          padding: const EdgeInsets.all(AppSpacing.lg),
                          child: Text(
                            l10n.accountBackupOther,
                            style: theme.textTheme.bodyMedium?.copyWith(
                              color: theme.colorScheme.onTertiaryContainer,
                            ),
                          ),
                        ),
                      ),
                    ],
                    const SizedBox(height: AppSpacing.xl),
                    _Heading(l10n.accountBackupKept),
                    for (final (icon, text) in [
                      (Icons.mosque_outlined, l10n.accountBackupWorship),
                      (Icons.school_outlined, l10n.accountBackupAcademy),
                      (Icons.menu_book_outlined, l10n.accountBackupQuran),
                      (Icons.auto_awesome_outlined, l10n.accountBackupAdhkar),
                      (Icons.bookmark_outline, l10n.accountBackupReading),
                      (Icons.badge_outlined, l10n.accountBackupName),
                    ])
                      ListTile(
                        contentPadding: EdgeInsets.zero,
                        leading: MadarRowIcon(icon),
                        title: Text(text),
                      ),
                    SwitchListTile(
                      key: const Key('backup-excuse'),
                      contentPadding: EdgeInsets.zero,
                      secondary: const MadarRowIcon(Icons.event_busy_outlined),
                      title: Text(l10n.accountBackupExcuse),
                      subtitle: Text(l10n.accountBackupExcuseHint),
                      value: _excuse,
                      onChanged: (value) => setState(() => _excuse = value),
                    ),
                    const SizedBox(height: AppSpacing.lg),
                    _Heading(l10n.accountBackupNever),
                    Text(l10n.accountBackupNeverBody, style: muted),
                    const SizedBox(height: AppSpacing.xl),
                    Text(l10n.accountBackupProtection, style: muted),
                    Align(
                      alignment: AlignmentDirectional.centerStart,
                      child: TextButton(
                        onPressed: () => unawaited(
                          launchUrl(
                            privacyPolicyUri,
                            mode: LaunchMode.externalApplication,
                          ),
                        ),
                        child: Text(l10n.accountPrivacyPolicy),
                      ),
                    ),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.symmetric(vertical: AppSpacing.md),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    FilledButton(
                      key: const Key('backup-agree'),
                      style: FilledButton.styleFrom(
                        minimumSize: const Size(0, 52),
                      ),
                      onPressed: user == null || !user.confirmed
                          ? null
                          : () => _answer(agree: true),
                      child: Text(
                        l10n.accountBackupAgree,
                        textAlign: TextAlign.center,
                      ),
                    ),
                    const SizedBox(height: AppSpacing.sm),
                    TextButton(
                      key: const Key('backup-later'),
                      onPressed: () => _answer(agree: false),
                      child: Text(l10n.accountBackupLater),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _Heading extends StatelessWidget {
  const _Heading(this.text);

  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(bottom: AppSpacing.sm),
    child: Semantics(
      header: true,
      child: Text(text, style: Theme.of(context).textTheme.titleMedium),
    ),
  );
}
