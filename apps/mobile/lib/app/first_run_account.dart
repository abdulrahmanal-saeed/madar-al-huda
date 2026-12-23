import 'dart:math' as math;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/auth/google_account.dart';
import '../core/localization/l10n_extension.dart';
import '../core/theme/app_look.dart';
import '../core/theme/app_theme.dart';
import '../core/theme/app_tokens.dart';
import '../core/widgets/app_style.dart';
import '../core/widgets/madar_loader.dart';
import '../features/settings/application/settings_controller.dart';
import 'startup_splash.dart';

class FirstRunAccount extends ConsumerStatefulWidget {
  const FirstRunAccount({required this.onContinue, super.key});

  final VoidCallback onContinue;

  @override
  ConsumerState<FirstRunAccount> createState() => _FirstRunAccountState();
}

enum _BrowserStatus { idle, opening, opened, failed }

class _FirstRunAccountState extends ConsumerState<FirstRunAccount> {
  _BrowserStatus _status = _BrowserStatus.idle;

  Future<void> _signIn(Future<bool> Function() launch) async {
    if (_status == _BrowserStatus.opening) return;
    setState(() => _status = _BrowserStatus.opening);
    try {
      final opened = await launch();
      if (mounted && _status == _BrowserStatus.opening) {
        setState(
          () =>
              _status = opened ? _BrowserStatus.opened : _BrowserStatus.failed,
        );
      }
    } catch (_) {
      if (mounted) setState(() => _status = _BrowserStatus.failed);
    }
  }

  @override
  Widget build(BuildContext context) {
    final auth = ref.watch(googleAuthProvider);
    if (auth != null) {
      ref.listen(googleAccountUserProvider, (_, next) {
        if (next.value != null) {
          widget.onContinue();
        } else if (next.hasError &&
            (_status == _BrowserStatus.opening ||
                _status == _BrowserStatus.opened)) {
          setState(() => _status = _BrowserStatus.failed);
        }
      });
    }

    final l10n = context.l10n;
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    final opening = _status == _BrowserStatus.opening;
    final browserMessage = switch (_status) {
      _BrowserStatus.idle => null,
      _BrowserStatus.opening => l10n.firstRunGoogleOpening,
      _BrowserStatus.opened => l10n.firstRunGoogleOpened,
      _BrowserStatus.failed => l10n.settingsGoogleSignInError,
    };
    final googleLabel = arabic
        ? 'المتابعة بحساب Google'
        : 'Continue with Google';

    return CustomScrollView(
      slivers: [
        SliverFillRemaining(
          hasScrollBody: false,
          child: Center(
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 400),
              child: Padding(
                padding: const EdgeInsets.fromLTRB(
                  AppSpacing.xl,
                  AppSpacing.xxl,
                  AppSpacing.xl,
                  AppSpacing.xl,
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    const Spacer(),
                    const Center(
                      child: AppDecoration(
                        M3Decoration.welcome,
                        own: _WelcomeEmblem(),
                        height: 160,
                      ),
                    ),
                    const SizedBox(height: AppSpacing.xl),
                    Semantics(
                      header: true,
                      child: Text(
                        context.word(
                          AppWord.welcomeTitle,
                          l10n.firstRunAccountTitle,
                        ),
                        textAlign: TextAlign.center,
                        style: theme.textTheme.headlineSmall?.copyWith(
                          fontFamily: AppTheme.displayFontFamily,
                          fontSize: 26,
                          height: 1.4,
                        ),
                      ),
                    ),
                    const SizedBox(height: AppSpacing.md),
                    Text(
                      context.word(
                        AppWord.welcomeBody,
                        l10n.firstRunAccountBody,
                      ),
                      textAlign: TextAlign.center,
                      style: theme.textTheme.bodyLarge?.copyWith(
                        color: colors.onSurfaceVariant,
                        height: 1.7,
                      ),
                    ),
                    const SizedBox(height: AppSpacing.lg),
                    const _PrivacyNote(),
                    const Spacer(),
                    const SizedBox(height: AppSpacing.xl),
                    if (auth != null) ...[
                      FilledButton.icon(
                        key: const Key('first-run-google'),
                        style: FilledButton.styleFrom(
                          minimumSize: const Size(0, 52),
                        ),
                        onPressed: opening
                            ? null
                            : () => _signIn(() => signInWithGoogle(auth)),
                        icon: const _GoogleMark(),
                        label: Text(googleLabel, textAlign: TextAlign.center),
                      ),
                      const SizedBox(height: AppSpacing.sm),
                    ],
                    OutlinedButton(
                      key: const Key('first-run-guest'),
                      style: OutlinedButton.styleFrom(
                        minimumSize: const Size(0, 52),
                        side: BorderSide(color: colors.outline),
                      ),
                      onPressed: widget.onContinue,
                      child: Text(
                        l10n.firstRunContinueAsGuest,
                        textAlign: TextAlign.center,
                      ),
                    ),
                    if (browserMessage != null)
                      Padding(
                        padding: const EdgeInsets.only(top: AppSpacing.sm),
                        child: Semantics(
                          liveRegion: true,
                          child: Text(
                            browserMessage,
                            textAlign: TextAlign.center,
                            style: theme.textTheme.bodySmall?.copyWith(
                              color: _status == _BrowserStatus.failed
                                  ? colors.error
                                  : colors.onSurfaceVariant,
                            ),
                          ),
                        ),
                      ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ],
    );
  }
}

const _privacyAr =
    'لا نعرض اسمك لأحد. يبقى تقدمك على جهازك ما لم توافق على حفظه في حسابك.';
const _privacyEn =
    'We never show your name. Your progress stays on your device unless you '
    'agree to keep it in your account.';

/// The design's privacy promise under the welcome text.
class _PrivacyNote extends StatelessWidget {
  const _PrivacyNote();

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    final text = arabic ? _privacyAr : _privacyEn;
    return Container(
      padding: const EdgeInsets.all(AppSpacing.md),
      decoration: BoxDecoration(
        color: colors.surfaceContainerLow,
        borderRadius: context.corners(AppRadii.lg),
        border: Border.all(color: colors.outlineVariant),
      ),
      child: Row(
        children: [
          Icon(Icons.verified_user_outlined, size: 22, color: colors.primary),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Text(
              text,
              style: theme.textTheme.bodySmall?.copyWith(
                color: colors.onSurfaceVariant,
                height: 1.6,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// Google's mark on a white disc, so it reads on the indigo button.
class _GoogleMark extends StatelessWidget {
  const _GoogleMark();

  @override
  Widget build(BuildContext context) => Container(
    width: 26,
    height: 26,
    decoration: const BoxDecoration(
      color: Color(0xffffffff),
      shape: BoxShape.circle,
    ),
    alignment: Alignment.center,
    child: Image.asset(
      'assets/brand/google-g.png',
      width: 16,
      height: 16,
      excludeFromSemantics: true,
    ),
  );
}

class _WelcomeEmblem extends ConsumerWidget {
  const _WelcomeEmblem();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final reduceMotion = ref.watch(
      settingsControllerProvider.select((settings) => settings.reduceMotion),
    );
    final animate =
        !StartupSplash.isVisibleOf(context) &&
        !reduceMotion &&
        !MediaQuery.disableAnimationsOf(context);
    return DecoratedBox(
      decoration: BoxDecoration(
        shape: BoxShape.circle,
        border: Border.all(color: colors.outlineVariant),
        gradient: RadialGradient(
          colors: [colors.surfaceContainerHigh, colors.surface],
        ),
      ),
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: SizedBox.square(
          dimension: 112,
          child: Stack(
            alignment: Alignment.center,
            children: [
              Image.asset(
                MadarLoader.emblemAsset,
                width: 96,
                color: colors.onSurface,
                excludeFromSemantics: true,
              ),
              TweenAnimationBuilder<double>(
                tween: Tween(begin: 0, end: animate ? 1 : 0),
                duration: animate ? const Duration(seconds: 3) : Duration.zero,
                curve: Curves.easeInOutCubic,
                builder: (context, turns, child) => Transform.rotate(
                  key: const Key('first-run-orbit'),
                  angle: turns * 2 * math.pi,
                  // Centre the rotation on the orbit inside the logo artwork.
                  alignment: const Alignment(.01, .22),
                  child: child,
                ),
                child: Image.asset(
                  MadarLoader.orbitAsset,
                  width: 96,
                  color: theme.brightness == Brightness.dark
                      ? const Color(0xffff7f5f)
                      : null,
                  excludeFromSemantics: true,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
