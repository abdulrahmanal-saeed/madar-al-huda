import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/auth/account_auth.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';

/// Offers Google sign-in to guests on builds that support it.
class AcademyAccountPrompt extends ConsumerStatefulWidget {
  const AcademyAccountPrompt({super.key});

  @override
  ConsumerState<AcademyAccountPrompt> createState() =>
      _AcademyAccountPromptState();
}

class _AcademyAccountPromptState extends ConsumerState<AcademyAccountPrompt> {
  bool _opening = false;

  void _showError() {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(context.l10n.settingsGoogleSignInError)),
    );
  }

  Future<void> _signIn(AccountAuth auth) async {
    if (_opening) return;
    setState(() => _opening = true);
    try {
      await auth.signInWithGoogle();
    } catch (_) {
      if (mounted) _showError();
    } finally {
      if (mounted) setState(() => _opening = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(accountAuthProvider);
    if (auth == null || ref.watch(signedInUserProvider) != null) {
      return const SizedBox.shrink();
    }

    final l10n = context.l10n;
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.lg),
      child: Card(
        key: const ValueKey('academy-account-prompt'),
        margin: EdgeInsets.zero,
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.lg),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  const MadarBadge(
                    icon: Icons.person_outline,
                    tone: MadarTone.warm,
                  ),
                  const SizedBox(width: AppSpacing.md),
                  Expanded(
                    child: Text(
                      l10n.academyAccountPromptTitle,
                      style: theme.textTheme.titleMedium,
                    ),
                  ),
                ],
              ),
              const SizedBox(height: AppSpacing.sm),
              Text(
                l10n.academyAccountPromptBody,
                style: theme.textTheme.bodyMedium,
              ),
              const SizedBox(height: AppSpacing.sm),
              OutlinedButton.icon(
                key: const ValueKey('academy-account-sign-in'),
                onPressed: _opening ? null : () => _signIn(auth),
                icon: const Icon(Icons.login),
                label: Text(l10n.settingsGoogleSignIn),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
