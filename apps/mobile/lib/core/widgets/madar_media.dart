import 'dart:async';
import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';

import '../../app/startup_splash.dart';
import '../theme/app_look.dart';
import '../theme/app_tokens.dart';

/// The photographs bundled for the redesign: only the location and the
/// Kaaba are pictures; every other screen uses the design's own shapes.
abstract final class MadarImages {
  static const kaaba = 'assets/images/kaaba.webp';
  static const locationMap = 'assets/images/location_map.webp';
  static const locationPin = 'assets/images/location_pin.webp';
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
    duration: AppLook.of(context).time(widget.delay + _length),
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
        borderRadius: context.corners(AppRadii.xl),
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
