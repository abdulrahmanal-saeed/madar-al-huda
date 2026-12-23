import 'package:material_ui/material_ui.dart';

import '../theme/app_look.dart';

/// The surfaced cards and controls used in the approved light and dark layouts.
class MadarPanel extends StatelessWidget {
  const MadarPanel({
    required this.child,
    this.padding = const EdgeInsets.all(16),
    this.radius,
    this.color,
    this.gradient,
    this.onTap,
    super.key,
  });

  final Widget child;
  final EdgeInsetsGeometry padding;

  /// The released design's card corners when nothing else is asked for.
  final BorderRadiusGeometry? radius;
  final Color? color;
  final Gradient? gradient;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final radius = this.radius ?? context.corners(18);
    // The design's card: flat white (or the night surface) under a hairline,
    // without shadows.
    return Material(
      type: MaterialType.transparency,
      clipBehavior: Clip.antiAlias,
      shape: RoundedRectangleBorder(
        borderRadius: radius,
        side: BorderSide(color: scheme.outlineVariant),
      ),
      child: Ink(
        decoration: BoxDecoration(
          borderRadius: radius,
          color: gradient == null ? color ?? scheme.surfaceContainerLow : null,
          gradient: gradient,
        ),
        child: InkWell(
          onTap: onTap,
          child: Padding(padding: padding, child: child),
        ),
      ),
    );
  }
}

/// The page background. The design keeps pages plain, so this only passes
/// its child through; it stays so every screen keeps one place to change it.
class MadarBackdrop extends StatelessWidget {
  const MadarBackdrop({required this.child, super.key});

  final Widget child;

  @override
  Widget build(BuildContext context) => child;
}
