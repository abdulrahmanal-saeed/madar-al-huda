import 'dart:async';
import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';

import '../../app/startup_splash.dart';
import '../theme/app_tokens.dart';

/// The photographs bundled for the redesign.
abstract final class MadarImages {
  static const kaaba = 'assets/images/kaaba.webp';
  static const locationMap = 'assets/images/location_map.webp';
  static const locationPin = 'assets/images/location_pin.webp';
  static const todayBanner = 'assets/images/today_banner.webp';
  static const crescent = 'assets/images/crescent.webp';
  static const academyCover = 'assets/images/academy_cover.webp';
  static const articleFeatured = 'assets/images/article_featured.webp';
  static const articleDhikr = 'assets/images/article_dhikr.webp';
  static const articleBirr = 'assets/images/article_birr.webp';
  static const articleIlm = 'assets/images/article_ilm.webp';
  static const journeySabr = 'assets/images/journey_sabr.webp';
  static const journeyShukr = 'assets/images/journey_shukr.webp';
  static const journeyTawba = 'assets/images/journey_tawba.webp';
  static const journeyTalibIlm = 'assets/images/journey_talib_ilm.webp';
  static const journeyEmpty = 'assets/images/journey_empty.webp';
  static const namePageBackground = 'assets/images/name_page_bg.webp';
  static const libraryCompanions = 'assets/images/library_companions.webp';
  static const libraryProphetStories =
      'assets/images/library_prophet_stories.webp';
  static const libraryLessons = 'assets/images/library_lessons.webp';

  static const nameMedallions = [
    'assets/images/name_medallion_1.webp',
    'assets/images/name_medallion_2.webp',
    'assets/images/name_medallion_3.webp',
    'assets/images/name_medallion_4.webp',
    'assets/images/name_medallion_5.webp',
  ];

  /// The article pictures, picked by a stable key so an article keeps its
  /// picture from one visit to the next.
  static const _articles = [articleDhikr, articleBirr, articleIlm];

  static String article(String key) => _articles[_stable(key) % 3];

  /// The journey pictures, picked by the journey's id and title.
  static String journey(String key) {
    final text = key.toLowerCase();
    if (text.contains('sabr') || key.contains('صبر')) return journeySabr;
    if (text.contains('shukr') || key.contains('شكر')) return journeyShukr;
    if (text.contains('tawb') || key.contains('توب')) return journeyTawba;
    if (text.contains('ilm') || key.contains('علم')) return journeyTalibIlm;
    const all = [journeySabr, journeyShukr, journeyTawba, journeyTalibIlm];
    return all[_stable(key) % all.length];
  }

  static String nameMedallion(int index) =>
      nameMedallions[index.abs() % nameMedallions.length];

  static int _stable(String key) =>
      key.codeUnits.fold(0, (sum, unit) => (sum * 31 + unit) & 0x3FFFFFFF);
}

/// A bundled photograph, cropped to fill its box with rounded corners.
class MadarPhoto extends StatelessWidget {
  const MadarPhoto(
    this.asset, {
    super.key,
    this.height,
    this.width,
    this.aspectRatio,
    this.radius = 18,
    this.alignment = Alignment.center,
    this.shade = false,
  });

  final String asset;
  final double? height;
  final double? width;
  final double? aspectRatio;
  final double radius;
  final Alignment alignment;

  /// Darkens the lower part so white text on top stays readable.
  final bool shade;

  @override
  Widget build(BuildContext context) {
    Widget image = Image.asset(
      asset,
      fit: BoxFit.cover,
      alignment: alignment,
      width: width,
      height: height,
      gaplessPlayback: true,
      excludeFromSemantics: true,
      cacheWidth: 1024,
    );
    if (shade) {
      image = Stack(
        fit: StackFit.passthrough,
        children: [
          image,
          const Positioned.fill(
            child: DecoratedBox(
              decoration: BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment.topCenter,
                  end: Alignment.bottomCenter,
                  colors: [Color(0x00000000), Color(0xB3140F2E)],
                  stops: [.35, 1],
                ),
              ),
            ),
          ),
        ],
      );
    }
    if (aspectRatio != null) {
      image = AspectRatio(aspectRatio: aspectRatio!, child: image);
    }
    return ClipRRect(borderRadius: BorderRadius.circular(radius), child: image);
  }
}

/// Fades and lifts its child in once, after [delay]. Used to bring the
/// cards of a screen in one after another.
class RiseIn extends StatefulWidget {
  const RiseIn({
    required this.child,
    super.key,
    this.delay = Duration.zero,
    this.distance = 16,
  });

  /// A delay for the [index]th item of a list, capped so long lists don't
  /// keep the last items waiting.
  RiseIn.stagger({
    required int index,
    required this.child,
    super.key,
    this.distance = 16,
  }) : delay = Duration(milliseconds: 60 * math.min(index, 8));

  final Widget child;
  final Duration delay;
  final double distance;

  @override
  State<RiseIn> createState() => _RiseInState();
}

class _RiseInState extends State<RiseIn> with SingleTickerProviderStateMixin {
  static const _length = Duration(milliseconds: 420);

  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: widget.delay + _length,
  );
  late final Animation<double> _curve = CurvedAnimation(
    parent: _controller,
    curve: Interval(
      widget.delay.inMilliseconds / (widget.delay + _length).inMilliseconds,
      1,
      curve: Curves.easeOutCubic,
    ),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final still = MediaQuery.maybeDisableAnimationsOf(context) ?? false;
    // Behind the startup splash nothing is seen yet, so wait for it to go.
    final hidden = StartupSplash.isVisibleOf(context);
    if (still) {
      _controller.value = 1;
    } else if (!hidden && _controller.value == 0 && !_controller.isAnimating) {
      unawaited(_controller.forward());
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AnimatedBuilder(
    animation: _curve,
    builder: (context, child) => Opacity(
      opacity: _curve.value,
      child: Transform.translate(
        offset: Offset(0, widget.distance * (1 - _curve.value)),
        child: child,
      ),
    ),
    child: widget.child,
  );
}

/// The location picture: a map that drifts slowly, with a pin that drops in
/// and bobs while rings pulse out under it. The motion plays a few times and
/// then rests, and stays still when the platform asks for reduced motion.
class LocationHero extends StatefulWidget {
  const LocationHero({super.key, this.height = 200});

  final double height;

  @override
  State<LocationHero> createState() => _LocationHeroState();
}

class _LocationHeroState extends State<LocationHero>
    with SingleTickerProviderStateMixin {
  static const _cycles = 3;

  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 1600 * _cycles),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final still = MediaQuery.maybeDisableAnimationsOf(context) ?? false;
    // Behind the startup splash nothing is seen yet, so wait for it to go.
    final hidden = StartupSplash.isVisibleOf(context);
    if (still) {
      _controller.value = 1;
    } else if (!hidden && _controller.value == 0 && !_controller.isAnimating) {
      unawaited(_controller.forward());
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return SizedBox(
      height: widget.height,
      child: ClipRRect(
        borderRadius: AppRadii.xlAll,
        child: AnimatedBuilder(
          animation: _controller,
          builder: (context, _) {
            final t = _controller.value;
            // Where we are inside the current bob, from 0 to 1.
            final cycle = (t * _cycles) % 1;
            final drop = Curves.bounceOut.transform(
              (t * _cycles * 2.5).clamp(0, 1).toDouble(),
            );
            final bob = t >= 1 ? 0.0 : math.sin(cycle * math.pi) * 8;
            return Stack(
              fit: StackFit.expand,
              children: [
                Transform.scale(
                  scale: 1.04 + .06 * t,
                  child: Image.asset(
                    MadarImages.locationMap,
                    fit: BoxFit.cover,
                    gaplessPlayback: true,
                    excludeFromSemantics: true,
                  ),
                ),
                if (t < 1)
                  CustomPaint(
                    painter: _PulsePainter(
                      progress: cycle,
                      color: scheme.secondary,
                      centerShift: .18,
                    ),
                  ),
                Align(
                  alignment: const Alignment(0, -.1),
                  child: Transform.translate(
                    offset: Offset(0, -40 * (1 - drop) - bob),
                    child: Opacity(
                      opacity: drop.clamp(0, 1).toDouble(),
                      child: Image.asset(
                        MadarImages.locationPin,
                        height: widget.height * .42,
                        excludeFromSemantics: true,
                        gaplessPlayback: true,
                      ),
                    ),
                  ),
                ),
              ],
            );
          },
        ),
      ),
    );
  }
}

class _PulsePainter extends CustomPainter {
  const _PulsePainter({
    required this.progress,
    required this.color,
    this.centerShift = 0,
  });

  final double progress;
  final Color color;

  /// How far below the middle the rings sit, as a share of the height.
  final double centerShift;

  @override
  void paint(Canvas canvas, Size size) {
    final center = size.center(Offset(0, size.height * centerShift));
    final base = size.shortestSide * .12;
    for (final shift in const [0.0, .5]) {
      final p = (progress + shift) % 1;
      canvas.drawOval(
        Rect.fromCenter(
          center: center,
          width: base * (1 + 3 * p) * 2,
          height: base * (1 + 3 * p) * .8,
        ),
        Paint()
          ..style = PaintingStyle.stroke
          ..strokeWidth = 2
          ..color = color.withValues(alpha: .55 * (1 - p)),
      );
    }
  }

  @override
  bool shouldRepaint(_PulsePainter oldDelegate) =>
      oldDelegate.progress != progress || oldDelegate.color != color;
}

/// The crescent from the Today design: it rises in, floats up and down a few
/// times with a soft orange glow, then rests. Finite, so screens settle.
class CrescentBob extends StatefulWidget {
  const CrescentBob({super.key, this.size = 34});

  final double size;

  @override
  State<CrescentBob> createState() => _CrescentBobState();
}

class _CrescentBobState extends State<CrescentBob>
    with SingleTickerProviderStateMixin {
  static const _cycles = 3;

  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 1600 * _cycles),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final still = MediaQuery.maybeDisableAnimationsOf(context) ?? false;
    // Behind the startup splash nothing is seen yet, so wait for it to go.
    final hidden = StartupSplash.isVisibleOf(context);
    if (still) {
      _controller.value = 1;
    } else if (!hidden && _controller.value == 0 && !_controller.isAnimating) {
      unawaited(_controller.forward());
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AnimatedBuilder(
      animation: _controller,
      builder: (context, child) {
        final t = _controller.value;
        final cycle = (t * _cycles) % 1;
        final appear = Curves.easeOut.transform(
          (t * _cycles * 2).clamp(0, 1).toDouble(),
        );
        final bob = t >= 1 ? 0.0 : math.sin(cycle * math.pi) * 12;
        return Opacity(
          opacity: appear,
          child: Transform.translate(offset: Offset(0, -bob), child: child),
        );
      },
      child: DecoratedBox(
        decoration: const BoxDecoration(
          shape: BoxShape.circle,
          boxShadow: [BoxShadow(color: Color(0x99E8613C), blurRadius: 16)],
        ),
        child: Image.asset(
          MadarImages.crescent,
          width: widget.size,
          height: widget.size,
          excludeFromSemantics: true,
          gaplessPlayback: true,
        ),
      ),
    );
  }
}
