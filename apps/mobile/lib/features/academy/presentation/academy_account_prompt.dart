import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/auth/google_account.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/storage/storage_providers.dart';
import '../../../core/widgets/madar_surfaces.dart';

/// Remembers that the Academy's account note was shown on this device.
const academyAccountPromptSeenKey = 'academy.accountPromptSeen';

/// Shows, once per device, a note that Academy progress is kept on this
/// device only, with an invitation to sign in with Google.
///
/// It must not promise more than the app does: signing in does not move or
/// back up progress today (decision D-11, privacy policy), and the note says
/// so. It only appears where Google sign-in is available (the Android build
/// with the account service configured) and nobody is signed in.
class AcademyAccountPrompt extends ConsumerStatefulWidget {
  const AcademyAccountPrompt({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<AcademyAccountPrompt> createState() =>
      _AcademyAccountPromptState();
}

class _AcademyAccountPromptState extends ConsumerState<AcademyAccountPrompt> {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _maybeShow());
  }

  Future<void> _maybeShow() async {
    if (!mounted) return;
    final auth = ref.read(googleAuthProvider);
    if (auth == null || auth.currentUser != null) return;
    final store = ref.read(keyValueStoreProvider);
    if (store.getBool(academyAccountPromptSeenKey) ?? false) return;
    try {
      await store.setBool(academyAccountPromptSeenKey, value: true);
    } catch (_) {
      // If it cannot be remembered, show it at most once in this session.
    }
    if (!mounted) return;
    final signIn = await showDialog<bool>(
      context: context,
      builder: (_) => const _AccountNote(),
    );
    if (signIn != true || !mounted) return;
    final l10n = context.l10n;
    final messenger = ScaffoldMessenger.of(context);
    try {
      if (!await signInWithGoogle(auth)) throw StateError('No browser');
    } catch (_) {
      messenger.showSnackBar(
        SnackBar(content: Text(l10n.settingsGoogleSignInError)),
      );
    }
  }

  @override
  Widget build(BuildContext context) => widget.child;
}

class _AccountNote extends StatelessWidget {
  const _AccountNote();

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    return AlertDialog(
      key: const ValueKey('academy-account-prompt'),
      icon: const Center(
        child: MadarBadge(
          icon: Icons.phone_android_outlined,
          tone: MadarTone.warm,
          size: 52,
        ),
      ),
      title: Text(
        l10n.academyAccountPromptTitle,
        textAlign: TextAlign.center,
        style: Theme.of(context).textTheme.titleLarge
            ?.copyWith(fontWeight: FontWeight.w700),
      ),
      content: Text(l10n.academyAccountPromptBody),
      actions: [
        TextButton(
          onPressed: () => Navigator.of(context).pop(false),
          child: Text(l10n.academyAccountPromptLater),
        ),
        FilledButton.icon(
          key: const ValueKey('academy-account-sign-in'),
          onPressed: () => Navigator.of(context).pop(true),
          icon: const Icon(Icons.login),
          label: Text(l10n.settingsGoogleSignIn),
        ),
      ],
    );
  }
}
