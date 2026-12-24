/// The visual language of the Academy path: status markers, the winding
/// track map of a level and the sheets that explain a lock and how to open
/// it.
library;

import 'dart:async';

import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../domain/academy_path.dart';

/// Round marker for a lesson or track in [status]. [icon] is shown inside
/// open markers; done, passed and locked markers carry a small badge.
class AcademyStatusNode extends StatelessWidget {
  const AcademyStatusNode({
    required this.status,
    super.key,
    this.icon,
    this.label,
    this.size = 40,
    this.progress,
  });

  final AcademyStepStatus status;
  final IconData? icon;

  /// Shown inside an open marker when there is no [icon] (a number).
  final String? label;
  final double size;

  /// For a current marker: how far along it is, drawn as a ring.
  final double? progress;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final badgeSize = size * .42;
    Widget? badge;
    late final Widget body;
    switch (status) {
      case AcademyStepStatus.done:
      case AcademyStepStatus.passedByExam:
        final byExam = status == AcademyStepStatus.passedByExam;
        body = _circle(
          color: byExam ? scheme.secondary : scheme.tertiary,
          child: icon == null
              ? Icon(Icons.check, color: scheme.onTertiary, size: size * .5)
              : Icon(icon, color: scheme.onTertiary, size: size * .45),
        );
        if (icon != null) {
          badge = _badge(
            badgeSize,
            byExam ? scheme.secondary : scheme.primary,
            scheme.surface,
            Icon(
              byExam ? Icons.fast_forward_rounded : Icons.check,
              size: badgeSize * .6,
              color: scheme.onPrimary,
            ),
          );
        }
      case AcademyStepStatus.current:
        body = Container(
          width: size,
          height: size,
          decoration: BoxDecoration(
            shape: BoxShape.circle,
            color: icon == null ? scheme.primary : scheme.surface,
            boxShadow: [
              BoxShadow(
                color: scheme.primary.withValues(alpha: .18),
                spreadRadius: size * .12,
              ),
            ],
          ),
          child: Stack(
            alignment: Alignment.center,
            children: [
              if (progress != null)
                Positioned.fill(
                  child: Padding(
                    padding: EdgeInsets.all(size * .06),
                    child: CircularProgressIndicator(
                      value: progress!.clamp(0.0, 1.0),
                      strokeWidth: size * .08,
                      strokeCap: StrokeCap.round,
                      backgroundColor: scheme.secondaryContainer,
                    ),
                  ),
                ),
              Icon(
                icon ?? Icons.play_arrow_rounded,
                size: size * .45,
                color: icon == null ? scheme.onPrimary : scheme.primary,
              ),
            ],
          ),
        );
      case AcademyStepStatus.open:
        body = _circle(
          color: scheme.surface,
          border: Border.all(color: scheme.primary, width: 2),
          child: icon != null
              ? Icon(icon, color: scheme.primary, size: size * .45)
              : Text(
                  label ?? '',
                  style: theme.textTheme.labelLarge?.copyWith(
                    color: scheme.primary,
                    fontWeight: FontWeight.w700,
                  ),
                ),
        );
      case AcademyStepStatus.locked:
        final muted = scheme.onSurfaceVariant;
        body = _circle(
          color: scheme.surfaceContainerHighest.withValues(alpha: .6),
          border: Border.all(color: scheme.surfaceContainerHighest, width: 2),
          child: Icon(
            icon ?? Icons.lock_outline,
            color: muted,
            size: size * .42,
          ),
        );
        if (icon != null) {
          badge = _badge(
            badgeSize,
            scheme.surface,
            scheme.surfaceContainerHighest,
            Icon(Icons.lock, size: badgeSize * .55, color: muted),
          );
        }
    }
    return SizedBox(
      width: size,
      height: size,
      child: Stack(
        clipBehavior: Clip.none,
        children: [
          body,
          if (badge != null)
            PositionedDirectional(bottom: -2, end: -2, child: badge),
        ],
      ),
    );
  }

  Widget _circle({
    required Color color,
    required Widget child,
    Border? border,
  }) => Container(
    width: size,
    height: size,
    alignment: Alignment.center,
    decoration: BoxDecoration(
      shape: BoxShape.circle,
      color: color,
      border: border,
    ),
    child: child,
  );

  Widget _badge(double s, Color fill, Color ring, Widget child) => Container(
    width: s,
    height: s,
    alignment: Alignment.center,
    decoration: BoxDecoration(
      shape: BoxShape.circle,
      color: fill,
      border: Border.all(color: ring, width: 2.5),
    ),
    child: child,
  );
}

/// One stop on the track map.
final class AcademyPathStop {
  const AcademyPathStop({
    required this.key,
    required this.title,
    required this.caption,
    required this.status,
    required this.icon,
    required this.onTap,
    this.progress,
  });

  final Key key;
  final String title;
  final String caption;
  final AcademyStepStatus status;
  final IconData icon;
  final VoidCallback onTap;
  final double? progress;
}

/// The tracks of a level as a winding path: stops alternate between the
/// start and end sides, joined by a line that is solid up to the learner and
/// dotted beyond.
class AcademyPathMap extends StatelessWidget {
  const AcademyPathMap({required this.stops, super.key});

  final List<AcademyPathStop> stops;

  static const double _step = 100;
  static const double _node = 60;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final rtl = Directionality.of(context) == TextDirection.rtl;
    return LayoutBuilder(
      builder: (context, constraints) {
        final width = constraints.maxWidth;
        // Fractions measured from the start edge.
        double startX(int i) => i.isEven ? .22 : .78;
        double x(int i) => rtl ? width * (1 - startX(i)) : width * startX(i);
        double y(int i) => _node / 2 + 8 + i * _step;
        final height = y(stops.length - 1) + _node / 2 + 16;
        return SizedBox(
          height: height,
          child: Stack(
            children: [
              Positioned.fill(
                child: CustomPaint(
                  painter: _PathPainter(
                    points: [
                      for (var i = 0; i < stops.length; i++) Offset(x(i), y(i)),
                    ],
                    reached: [for (final s in stops) s.status.isOpen],
                    solid: scheme.primary.withValues(alpha: .55),
                    dotted: scheme.outlineVariant,
                  ),
                ),
              ),
              for (var i = 0; i < stops.length; i++)
                ..._stop(context, stops[i], i, x(i), y(i), width, rtl),
            ],
          ),
        );
      },
    );
  }

  List<Widget> _stop(
    BuildContext context,
    AcademyPathStop stop,
    int i,
    double cx,
    double cy,
    double width,
    bool rtl,
  ) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final current = stop.status == AcademyStepStatus.current;
    final nodeSize = current ? _node + 8 : _node;
    // The label sits on the far side of the node, toward the centre.
    final onStartSide = i.isEven;
    final gap = nodeSize / 2 + AppSpacing.md;
    final labelWidth = width * .78 - gap - AppSpacing.sm;
    final left = (onStartSide != rtl) ? cx + gap : cx - gap - labelWidth;
    final captionColor = switch (stop.status) {
      AcademyStepStatus.current => scheme.primary,
      AcademyStepStatus.passedByExam => scheme.secondary,
      AcademyStepStatus.done => scheme.tertiary,
      _ => scheme.onSurfaceVariant,
    };
    final align = onStartSide ? TextAlign.start : TextAlign.end;
    final cross = onStartSide
        ? CrossAxisAlignment.start
        : CrossAxisAlignment.end;
    return [
      Positioned(
        left: cx - nodeSize / 2,
        top: cy - nodeSize / 2,
        child: Semantics(
          button: true,
          excludeSemantics: true,
          label: '${stop.title}, ${stop.caption}',
          child: GestureDetector(
            onTap: stop.onTap,
            child: AcademyStatusNode(
              status: stop.status,
              icon: stop.icon,
              size: nodeSize,
              progress: stop.progress,
            ),
          ),
        ),
      ),
      Positioned(
        left: left,
        top: cy - 26,
        width: labelWidth,
        child: InkWell(
          key: stop.key,
          onTap: stop.onTap,
          borderRadius: context.corners(AppRadii.md),
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: AppSpacing.xs),
            child: Column(
              crossAxisAlignment: cross,
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(
                  stop.title,
                  textAlign: align,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style:
                      (current
                              ? theme.textTheme.titleMedium
                              : theme.textTheme.titleSmall)
                          ?.copyWith(
                            fontWeight: FontWeight.w700,
                            color: stop.status == AcademyStepStatus.locked
                                ? Color.lerp(
                                    scheme.onSurfaceVariant,
                                    scheme.onSurface,
                                    .6,
                                  )
                                : scheme.onSurface,
                          ),
                ),
                const SizedBox(height: AppSpacing.xxs),
                Text(
                  stop.caption,
                  textAlign: align,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: captionColor,
                    fontWeight: stop.status == AcademyStepStatus.locked
                        ? FontWeight.w400
                        : FontWeight.w600,
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    ];
  }
}

class _PathPainter extends CustomPainter {
  const _PathPainter({
    required this.points,
    required this.reached,
    required this.solid,
    required this.dotted,
  });

  final List<Offset> points;
  final List<bool> reached;
  final Color solid;
  final Color dotted;

  @override
  void paint(Canvas canvas, Size size) {
    for (var i = 0; i < points.length - 1; i++) {
      final a = points[i], b = points[i + 1];
      final dy = (b.dy - a.dy) * .55;
      final path = Path()
        ..moveTo(a.dx, a.dy)
        ..cubicTo(a.dx, a.dy + dy, b.dx, b.dy - dy, b.dx, b.dy);
      if (reached[i + 1]) {
        canvas.drawPath(
          path,
          Paint()
            ..color = solid
            ..style = PaintingStyle.stroke
            ..strokeWidth = 4
            ..strokeCap = StrokeCap.round,
        );
      } else {
        final dot = Paint()..color = dotted;
        for (final metric in path.computeMetrics()) {
          for (var d = 6.0; d < metric.length; d += 11) {
            final t = metric.getTangentForOffset(d);
            if (t != null) canvas.drawCircle(t.position, 1.8, dot);
          }
        }
      }
    }
  }

  @override
  bool shouldRepaint(_PathPainter old) =>
      old.points != points ||
      old.reached != reached ||
      old.solid != solid ||
      old.dotted != dotted;
}

/// A small card that leads to the current track's exam.
class AcademySkipExamCard extends StatelessWidget {
  const AcademySkipExamCard({
    required this.title,
    required this.body,
    required this.examId,
    super.key,
  });

  final String title;
  final String body;
  final String examId;

  static const Key cardKey = ValueKey('academy-skip-exam');

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Material(
      key: cardKey,
      color: scheme.inverseSurface,
      borderRadius: context.corners(AppRadii.xl),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => context.push(AppRoutes.academyExam(examId)),
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.lg),
          child: Row(
            children: [
              Container(
                width: 48,
                height: 48,
                decoration: BoxDecoration(
                  color: scheme.onInverseSurface.withValues(alpha: .12),
                  borderRadius: context.corners(AppRadii.lg),
                ),
                child: Icon(
                  Icons.fast_forward_rounded,
                  color: scheme.onInverseSurface,
                ),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      title,
                      style: theme.textTheme.titleSmall?.copyWith(
                        color: scheme.onInverseSurface,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                    const SizedBox(height: AppSpacing.xxs),
                    Text(
                      body,
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: scheme.onInverseSurface.withValues(alpha: .8),
                      ),
                    ),
                  ],
                ),
              ),
              Icon(Icons.chevron_right, color: scheme.onInverseSurface),
            ],
          ),
        ),
      ),
    );
  }
}

/// One way to open something, inside a lock sheet.
class AcademyWayCard extends StatelessWidget {
  const AcademyWayCard({
    required this.icon,
    required this.title,
    super.key,
    this.subtitle,
    this.progress,
    this.secondary = false,
  });

  final IconData icon;
  final String title;
  final String? subtitle;
  final double? progress;
  final bool secondary;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final tint = secondary ? scheme.secondary : scheme.primary;
    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: Row(
          children: [
            Container(
              width: 40,
              height: 40,
              decoration: BoxDecoration(
                color: tint.withValues(alpha: .12),
                borderRadius: context.corners(AppRadii.md),
              ),
              child: Icon(icon, color: tint, size: 22),
            ),
            const SizedBox(width: AppSpacing.md),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    title,
                    style: theme.textTheme.titleSmall?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                  if (subtitle != null) ...[
                    const SizedBox(height: AppSpacing.xxs),
                    Text(
                      subtitle!,
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: scheme.onSurfaceVariant,
                      ),
                    ),
                  ],
                  if (progress != null) ...[
                    const SizedBox(height: AppSpacing.sm),
                    ClipRRect(
                      borderRadius: BorderRadius.circular(99),
                      child: LinearProgressIndicator(
                        value: progress,
                        minHeight: 5,
                        backgroundColor: scheme.surfaceContainerHighest,
                      ),
                    ),
                  ],
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// A bottom sheet that says why something is locked and what opens it.
Future<void> showAcademyLockSheet(
  BuildContext context, {
  required Widget header,
  required String title,
  required String body,
  List<Widget> ways = const [],
  String? primaryLabel,
  String? primaryRoute,
  String? secondaryLabel,
  String? secondaryRoute,
}) {
  final theme = Theme.of(context);
  return showModalBottomSheet<void>(
    context: context,
    showDragHandle: true,
    isScrollControlled: true,
    builder: (sheet) => SafeArea(
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(
          AppSpacing.gutter,
          0,
          AppSpacing.gutter,
          AppSpacing.xl,
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          mainAxisSize: MainAxisSize.min,
          children: [
            Center(child: header),
            const SizedBox(height: AppSpacing.md),
            Text(
              title,
              textAlign: TextAlign.center,
              style: theme.textTheme.titleLarge?.copyWith(
                fontWeight: FontWeight.w800,
              ),
            ),
            const SizedBox(height: AppSpacing.sm),
            Text(
              body,
              textAlign: TextAlign.center,
              style: theme.textTheme.bodyMedium?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
                height: 1.7,
              ),
            ),
            if (ways.isNotEmpty) ...[
              const SizedBox(height: AppSpacing.lg),
              for (final w in ways) ...[
                w,
                const SizedBox(height: AppSpacing.sm),
              ],
            ],
            const SizedBox(height: AppSpacing.md),
            if (primaryLabel != null && primaryRoute != null)
              FilledButton(
                onPressed: () {
                  Navigator.of(sheet).pop();
                  context.push(primaryRoute);
                },
                child: Text(primaryLabel),
              ),
            if (secondaryLabel != null && secondaryRoute != null) ...[
              const SizedBox(height: AppSpacing.sm),
              OutlinedButton.icon(
                onPressed: () {
                  Navigator.of(sheet).pop();
                  context.push(secondaryRoute);
                },
                icon: const Icon(Icons.fast_forward_rounded),
                label: Text(secondaryLabel),
              ),
            ],
          ],
        ),
      ),
    ),
  );
}

/// A lock header: the icon in a soft tile.
class AcademyLockHeader extends StatelessWidget {
  const AcademyLockHeader({super.key, this.icon = Icons.lock_outline});
  final IconData icon;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Container(
      width: 64,
      height: 64,
      decoration: BoxDecoration(
        color: scheme.primaryContainer,
        borderRadius: context.corners(AppRadii.xl),
      ),
      child: Icon(icon, size: 30, color: scheme.onPrimaryContainer),
    );
  }
}

/// A lock sheet with only an explanation.
void showAcademyNote(BuildContext context, String title, String body) {
  unawaited(
    showAcademyLockSheet(
      context,
      header: const AcademyLockHeader(),
      title: title,
      body: body,
    ),
  );
}

/// Label of the lock status for screen readers and captions.
String academyStatusLabel(BuildContext context, AcademyStepStatus status) {
  final l10n = context.l10n;
  return switch (status) {
    AcademyStepStatus.done => l10n.academyTrackStatusDone,
    AcademyStepStatus.passedByExam => l10n.academyTrackStatusByExam,
    AcademyStepStatus.current => l10n.academyTrackStatusCurrent,
    AcademyStepStatus.open => l10n.academyTrackStatusOpen,
    AcademyStepStatus.locked => l10n.academyTrackStatusLocked,
  };
}
