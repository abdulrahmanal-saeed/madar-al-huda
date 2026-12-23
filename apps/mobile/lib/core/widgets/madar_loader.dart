import 'dart:async';
import 'dart:math' as math;

import 'package:material_ui/material_ui.dart';

import '../config/m3_runtime_scope.dart';
import '../localization/l10n_extension.dart';
import '../theme/app_look.dart';
import 'app_style.dart';

/// The app's loading indicator: the Madar Al-Huda emblem, standing still,
/// with a light that runs around its orange orbit. Only the orbit moves.
///
/// With [color] (for example on a filled button) the emblem and the orbit
/// are both drawn in that colour so they stay visible on any background.
/// Without a [size] it fills the space it is given (64 when unbounded).
/// When the platform asks for reduced motion, the orbit is drawn whole and
/// still.
class MadarLoader extends StatefulWidget {
  const MadarLoader({super.key, this.size, this.color});

  final double? size;
  final Color? color;

  static const emblemAsset = 'assets/brand/loader-emblem.png';
  static const orbitAsset = 'assets/brand/loader-orbit.png';

  /// Height over width of the two layers.
  static const _aspect = 288 / 320;

  /// The orbit's centre within the layers (fitted from the logo artwork).
  static const _orbitCenter = Alignment(.01, .22);

  @override
  State<MadarLoader> createState() => _MadarLoaderState();
}

class _MadarLoaderState extends State<MadarLoader>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 1300),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    final loader = M3RuntimeScope.maybeOf(context)?.runtime.design.loader;
    final still =
        (MediaQuery.maybeDisableAnimationsOf(context) ?? false) ||
        AppLook.of(context)['loader'] == 'still' ||
        (loader != null && loader.enabled && loader.style == 'static');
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
  Widget build(BuildContext context) {
    final dark = Theme.of(context).brightness == Brightness.dark;
    final loader = M3RuntimeScope.maybeOf(context)?.runtime.design.loader;
    final customBranding = loader != null && loader.enabled;
    final emblem =
        widget.color ??
        (dark ? const Color(0xFFF3F0FA) : const Color(0xFF2B1F6B));
    final orbitTint = widget.color;
    final still =
        (MediaQuery.maybeDisableAnimationsOf(context) ?? false) ||
        AppLook.of(context)['loader'] == 'still' ||
        (customBranding && loader.style == 'static');
    return Semantics(
      label: context.word(AppWord.loading, context.l10n.loadingLabel),
      child: LayoutBuilder(
        builder: (context, constraints) {
          var width = widget.size ?? 64;
          if (widget.size == null && constraints.hasBoundedWidth) {
            width = math.min(
              constraints.maxWidth,
              constraints.hasBoundedHeight
                  ? constraints.maxHeight / MadarLoader._aspect
                  : constraints.maxWidth,
            );
            if (!width.isFinite || width <= 0 || width > 96) width = 64;
          }
          final height = width * MadarLoader._aspect;
          Widget orbit({double opacity = 1}) {
            if (customBranding) {
              return Opacity(
                opacity: opacity,
                child: M3ArtworkImage(
                  slot: 'orbit',
                  width: width,
                  height: height,
                  color: orbitTint?.withValues(alpha: opacity),
                  colorBlendMode: orbitTint == null ? null : BlendMode.srcIn,
                ),
              );
            }
            return Image.asset(
              MadarLoader.orbitAsset,
              width: width,
              height: height,
              color: orbitTint?.withValues(alpha: opacity),
              colorBlendMode: orbitTint == null ? null : BlendMode.srcIn,
              opacity: orbitTint == null && opacity < 1
                  ? AlwaysStoppedAnimation(opacity)
                  : null,
              excludeFromSemantics: true,
              gaplessPlayback: true,
            );
          }

          final emblemWidget = customBranding
              ? M3ArtworkImage(
                  slot: 'emblem',
                  width: width,
                  height: height,
                  color: emblem,
                  colorBlendMode: BlendMode.srcIn,
                )
              : Image.asset(
                  MadarLoader.emblemAsset,
                  width: width,
                  height: height,
                  color: emblem,
                  colorBlendMode: BlendMode.srcIn,
                  excludeFromSemantics: true,
                  gaplessPlayback: true,
                );
          return RepaintBoundary(
            child: SizedBox(
              width: width,
              height: height,
              child: Stack(
                children: [
                  emblemWidget,
                  if (still)
                    orbit()
                  else if (AppLook.of(context)['loader'] == 'pulse')
                    // Never empty and never full: it says "working", not
                    // how much is done.
                    AnimatedBuilder(
                      animation: _controller,
                      builder: (context, child) => Opacity(
                        opacity:
                            .3 +
                            .5 *
                                (.5 -
                                    .5 *
                                        math.cos(
                                          _controller.value * 2 * math.pi,
                                        )),
                        child: child,
                      ),
                      child: orbit(),
                    )
                  else ...[
                    orbit(opacity: .25),
                    AnimatedBuilder(
                      animation: _controller,
                      builder: (context, child) => ShaderMask(
                        blendMode: BlendMode.dstIn,
                        shaderCallback: (rect) => SweepGradient(
                          center: MadarLoader._orbitCenter,
                          colors: const [
                            Color(0x00FFFFFF),
                            Color(0x00FFFFFF),
                            Color(0xFFFFFFFF),
                          ],
                          stops: const [0, .35, 1],
                          transform: GradientRotation(
                            _controller.value * 2 * math.pi,
                          ),
                        ).createShader(rect),
                        child: child,
                      ),
                      child: orbit(),
                    ),
                  ],
                ],
              ),
            ),
          );
        },
      ),
    );
  }
}
