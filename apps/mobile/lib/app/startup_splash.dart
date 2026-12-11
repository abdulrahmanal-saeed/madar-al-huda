import 'dart:async';

import 'package:material_ui/material_ui.dart';

import '../core/localization/l10n_extension.dart';
import '../core/theme/brand_colors.dart';
import '../core/theme/brand_palette.dart';
import '../core/theme/brand_season.dart';
import '../core/widgets/madar_loader.dart';

class StartupSplash extends StatefulWidget {
  const StartupSplash({
    required this.child,
    required this.onDismissed,
    this.season = BrandSeason.regular,
    super.key,
  });

  final Widget child;
  final VoidCallback onDismissed;
  final BrandSeason season;

  static bool isVisibleOf(BuildContext context) =>
      context
          .dependOnInheritedWidgetOfExactType<_SplashVisibility>()
          ?.visible ??
      false;

  @override
  State<StartupSplash> createState() => _StartupSplashState();
}

class _StartupSplashState extends State<StartupSplash> {
  late final Timer _timer;
  bool _visible = true;

  @override
  void initState() {
    super.initState();
    _timer = Timer(const Duration(milliseconds: 1800), _dismiss);
  }

  @override
  void dispose() {
    _timer.cancel();
    super.dispose();
  }

  void _dismiss() {
    if (!_visible) return;
    _timer.cancel();
    setState(() => _visible = false);
    widget.onDismissed();
  }

  @override
  Widget build(BuildContext context) => Stack(
    fit: StackFit.expand,
    children: [
      ExcludeFocus(
        excluding: _visible,
        child: ExcludeSemantics(
          excluding: _visible,
          child: IgnorePointer(
            ignoring: _visible,
            child: _SplashVisibility(visible: _visible, child: widget.child),
          ),
        ),
      ),
      if (_visible) _SplashScreen(season: widget.season, onContinue: _dismiss),
    ],
  );
}

class _SplashVisibility extends InheritedWidget {
  const _SplashVisibility({required this.visible, required super.child});

  final bool visible;

  @override
  bool updateShouldNotify(_SplashVisibility oldWidget) =>
      oldWidget.visible != visible;
}

class _SplashScreen extends StatelessWidget {
  const _SplashScreen({required this.season, required this.onContinue});

  final BrandSeason season;
  final VoidCallback onContinue;

  @override
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    final l10n = context.l10n;
    final background =
        Theme.of(context).extension<BrandChrome>()?.splash ??
        BrandColors.fallback(season.profile(dark: dark)).chrome.splash;
    return Material(
      color: background,
      child: Semantics(
        image: true,
        button: true,
        label:
            '${l10n.appTitle}. ${l10n.appDedication}. ${l10n.splashContinue}',
        onTap: onContinue,
        excludeSemantics: true,
        child: InkWell(
          onTap: onContinue,
          child: season == BrandSeason.regular
              ? _AnimatedLogo(dark: dark)
              : _FadeIn(
                  child: Image.asset(
                    season.asset('splash', dark: dark),
                    key: const ValueKey('approved-startup-splash'),
                    fit: BoxFit.contain,
                    excludeFromSemantics: true,
                  ),
                ),
        ),
      ),
    );
  }
}

/// The approved logo, put together piece by piece: the emblem with a light
/// running round its orbit, then the wordmark, the verse and the dedication.
class _AnimatedLogo extends StatefulWidget {
  const _AnimatedLogo({required this.dark});

  final bool dark;

  @override
  State<_AnimatedLogo> createState() => _AnimatedLogoState();
}

class _AnimatedLogoState extends State<_AnimatedLogo>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 1400),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final still = MediaQuery.maybeDisableAnimationsOf(context) ?? false;
    if (still) {
      _controller.value = 1;
    } else if (_controller.value == 0 && !_controller.isAnimating) {
      unawaited(_controller.forward());
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  Animation<double> _step(
    double begin,
    double end, [
    Curve curve = Curves.easeOutCubic,
  ]) => CurvedAnimation(
    parent: _controller,
    curve: Interval(begin, end, curve: curve),
  );

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final mode = widget.dark ? 'dark' : 'light';
    final emblem = _step(0, .45, Curves.easeOutBack);
    final wordmark = _step(.2, .6);
    final verse = _step(.45, .8);
    final dedication = _step(.65, 1);
    Widget rise(Animation<double> a, Widget child, {double offset = .25}) =>
        FadeTransition(
          opacity: a,
          child: SlideTransition(
            position: Tween(
              begin: Offset(0, offset),
              end: Offset.zero,
            ).animate(a),
            child: child,
          ),
        );
    return SafeArea(
      child: Center(
        child: SingleChildScrollView(
          padding: const EdgeInsets.symmetric(horizontal: 32, vertical: 24),
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 360),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                FadeTransition(
                  opacity: emblem,
                  child: ScaleTransition(
                    scale: Tween(begin: .8, end: 1.0).animate(emblem),
                    child: _PulseRings(
                      color: theme.colorScheme.secondary,
                      child: const MadarLoader(size: 168),
                    ),
                  ),
                ),
                const SizedBox(height: 20),
                rise(
                  wordmark,
                  Image.asset(
                    'assets/brand/wordmark-$mode.png',
                    key: const ValueKey('approved-startup-splash'),
                    width: 230,
                    excludeFromSemantics: true,
                  ),
                ),
                const SizedBox(height: 36),
                rise(
                  verse,
                  Image.asset(
                    'assets/brand/splash-ayah-$mode.png',
                    width: 260,
                    excludeFromSemantics: true,
                  ),
                  offset: .4,
                ),
                const SizedBox(height: 56),
                FadeTransition(
                  opacity: dedication,
                  child: Column(
                    children: [
                      SizedBox(
                        width: 56,
                        child: Divider(
                          thickness: 1.5,
                          color: theme.colorScheme.secondary,
                        ),
                      ),
                      const SizedBox(height: 10),
                      Text(
                        context.l10n.appDedication,
                        textAlign: TextAlign.center,
                        style: theme.textTheme.bodyMedium?.copyWith(
                          color: theme.colorScheme.onSurfaceVariant,
                        ),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// Two soft rings that grow out from behind the emblem and fade.
class _PulseRings extends StatefulWidget {
  const _PulseRings({required this.color, required this.child});

  final Color color;
  final Widget child;

  @override
  State<_PulseRings> createState() => _PulseRingsState();
}

class _PulseRingsState extends State<_PulseRings>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 2400),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final still = MediaQuery.maybeDisableAnimationsOf(context) ?? false;
    if (still) {
      _controller.stop();
    } else if (!_controller.isAnimating) {
      unawaited(_controller.repeat());
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AnimatedBuilder(
    animation: _controller,
    builder: (context, child) => CustomPaint(
      painter: _RingsPainter(_controller.value, widget.color),
      child: child,
    ),
    child: widget.child,
  );
}

class _RingsPainter extends CustomPainter {
  const _RingsPainter(this.t, this.color);

  final double t;
  final Color color;

  @override
  void paint(Canvas canvas, Size size) {
    final center = size.center(Offset.zero);
    final base = size.shortestSide / 2;
    for (final shift in const [0.0, .5]) {
      final p = (t + shift) % 1;
      final paint = Paint()
        ..style = PaintingStyle.stroke
        ..strokeWidth = 1.5
        ..color = color.withValues(alpha: .28 * (1 - p));
      canvas.drawCircle(center, base * (.9 + .6 * p), paint);
    }
  }

  @override
  bool shouldRepaint(_RingsPainter oldDelegate) =>
      oldDelegate.t != t || oldDelegate.color != color;
}

/// Fades the seasonal artwork in.
class _FadeIn extends StatelessWidget {
  const _FadeIn({required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) {
    final still = MediaQuery.maybeDisableAnimationsOf(context) ?? false;
    return TweenAnimationBuilder<double>(
      tween: Tween(begin: still ? 1.0 : 0.0, end: 1),
      duration: const Duration(milliseconds: 600),
      curve: Curves.easeOut,
      builder: (context, value, child) => Opacity(
        opacity: value,
        child: Transform.scale(scale: .96 + .04 * value, child: child),
      ),
      child: child,
    );
  }
}
