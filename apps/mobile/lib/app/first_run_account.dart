import 'dart:math' as math;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/auth/google_account.dart';
import '../core/localization/l10n_extension.dart';
import '../core/theme/app_tokens.dart';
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
    final dark = theme.brightness == Brightness.dark;
    final browserMessage = switch (_status) {
      _BrowserStatus.idle => null,
      _BrowserStatus.opening => l10n.firstRunGoogleOpening,
      _BrowserStatus.opened => l10n.firstRunGoogleOpened,
      _BrowserStatus.failed => l10n.settingsGoogleSignInError,
    };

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
                  mainAxisAlignment: MainAxisAlignment.spaceEvenly,
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Column(
                      children: [
                        const _WelcomeEmblem(),
                        const SizedBox(height: AppSpacing.xl),
                        Semantics(
                          header: true,
                          child: Text(
                            l10n.firstRunAccountTitle,
                            textAlign: TextAlign.center,
                            style: theme.textTheme.headlineSmall,
                          ),
                        ),
                        const SizedBox(height: AppSpacing.sm),
                        Text(
                          l10n.firstRunAccountBody,
                          textAlign: TextAlign.center,
                          style: theme.textTheme.bodyLarge?.copyWith(
                            color: colors.onSurfaceVariant,
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: AppSpacing.xl),
                    Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        if (auth != null) ...[
                          FilledButton.icon(
                            key: const Key('first-run-google'),
                            style: FilledButton.styleFrom(
                              backgroundColor: dark
                                  ? const Color(0xff131314)
                                  : const Color(0xffffffff),
                              foregroundColor: dark
                                  ? const Color(0xffe3e3e3)
                                  : const Color(0xff1f1f1f),
                              side: BorderSide(
                                color: dark
                                    ? const Color(0xff8e918f)
                                    : const Color(0xff747775),
                              ),
                              minimumSize: const Size(0, 52),
                            ),
                            onPressed: _status == _BrowserStatus.opening
                                ? null
                                : () => _signIn(() => signInWithGoogle(auth)),
                            icon: Image.asset(
                              'assets/brand/google-g.png',
                              width: 18,
                              height: 18,
                              excludeFromSemantics: true,
                            ),
                            label: Text(
                              l10n.settingsGoogleSignIn,
                              textAlign: TextAlign.center,
                            ),
                          ),
                          const SizedBox(height: AppSpacing.sm),
                        ],
                        OutlinedButton.icon(
                          key: const Key('first-run-guest'),
                          style: OutlinedButton.styleFrom(
                            minimumSize: const Size(0, 52),
                            side: BorderSide(color: colors.outlineVariant),
                          ),
                          onPressed: widget.onContinue,
                          icon: const Icon(Icons.person_outline, size: 20),
                          label: Text(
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
