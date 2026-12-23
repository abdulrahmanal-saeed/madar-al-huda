import 'dart:math' as math;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/app_style.dart';
import '../../../core/widgets/icon_badge.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/academy_data.dart';
import '../data/academy_made_data.dart';
import '../domain/academy_models.dart';

/// Page frame shared by the Academy's browsing screens: loads the catalog and
/// shows a spinner, a retry message or an empty note instead of [builder].
class AcademyPage extends ConsumerWidget {
  const AcademyPage({
    required this.title,
    required this.builder,
    super.key,
    this.showWhenEmpty = false,
    this.background,
    this.actions,
  });

  final List<Widget>? actions;
  final String title;
  final Widget Function(
    BuildContext context,
    WidgetRef ref,
    AcademyCatalog catalog,
  )
  builder;

  /// Whether [builder] also runs for an empty catalog.
  final bool showWhenEmpty;

  /// Set on the page that is a main screen, which may have a picture behind it.
  final M3Screen? background;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final catalog = ref.watch(academyCatalogProvider);
    return Scaffold(
      appBar: AppBar(title: Text(title), actions: actions),
      body: _behind(
        SafeArea(
          top: false,
          child: catalog.when(
            loading: () => const Center(child: MadarLoader()),
            error: (_, _) => const AcademyRetry(),
            data: (data) => data.isEmpty && !showWhenEmpty
                ? Padding(
                    padding: const EdgeInsets.all(AppSpacing.gutter),
                    child: Center(
                      child: AppStatePanel.empty(l10n.academyNothingPublished),
                    ),
                  )
                : SingleChildScrollView(
                    padding: const EdgeInsets.symmetric(
                      vertical: AppSpacing.lg,
                    ),
                    child: ResponsiveContent(
                      child: builder(context, ref, data),
                    ),
                  ),
          ),
        ),
      ),
    );
  }

  Widget _behind(Widget child) => background == null
      ? child
      : ScreenBackground(screen: background!, child: child);
}

class AcademyRetry extends ConsumerWidget {
  const AcademyRetry({super.key, this.onRetry});

  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Center(
    child: AppStatePanel.problem(
      context.l10n.academyCouldNotLoad,
      retryKey: const ValueKey('academy-retry'),
      onRetry: onRetry ?? () => ref.invalidate(academyCatalogProvider),
    ),
  );
}

/// The lessons already looked for again in this run of the app.
final _askedAgainProvider = Provider<Set<String>>((_) => {});

/// In place of a lesson that is not there: withdrawn, or newer than the copy
/// on this phone, as when a notification announces it. The catalog is asked
/// for once more; the Academy itself stays one tap away.
class AcademyLessonGone extends ConsumerStatefulWidget {
  const AcademyLessonGone(this.lessonId, {super.key});

  final String lessonId;

  @override
  ConsumerState<AcademyLessonGone> createState() => _AcademyLessonGoneState();
}

class _AcademyLessonGoneState extends ConsumerState<AcademyLessonGone> {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted || !ref.read(_askedAgainProvider).add(widget.lessonId)) {
        return;
      }
      ref
        ..invalidate(academyCatalogProvider)
        ..invalidate(academyMadeProvider);
    });
  }

  @override
  Widget build(BuildContext context) => Column(
    key: const ValueKey('academy-lesson-gone'),
    mainAxisSize: MainAxisSize.min,
    children: [
      Text(context.l10n.academyLessonUnavailable, textAlign: TextAlign.center),
      const SizedBox(height: AppSpacing.lg),
      FilledButton(
        onPressed: () => context.go(AppRoutes.academy),
        child: Text(AppSection.academy.title(context.l10n)),
      ),
    ],
  );
}

/// A tappable row card: a leading icon, a title, a subtitle line, optional
/// progress and a trailing check or chevron.
class AcademyTile extends StatelessWidget {
  const AcademyTile({
    required this.title,
    required this.subtitle,
    required this.route,
    super.key,
    this.progress,
    this.done = false,
    this.icon,
    this.leading,
    this.onTap,
  });

  final String title;
  final String subtitle;
  final String route;

  /// In place of opening [route].
  final VoidCallback? onTap;
  final double? progress;
  final bool done;

  /// Shown in a tinted badge before the text. Ignored when [leading] is set.
  final IconData? icon;
  final Widget? leading;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final value = progress?.clamp(0.0, 1.0);
    final complete = done || (value != null && value >= 1);
    final lead = leading ?? (icon == null ? null : IconBadge(icon: icon!));
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.md),
      child: Card(
        margin: EdgeInsets.zero,
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          onTap: onTap ?? () => context.push(route),
          child: Padding(
            padding: const EdgeInsets.all(AppSpacing.lg),
            child: Row(
              children: [
                if (lead != null) ...[
                  lead,
                  const SizedBox(width: AppSpacing.lg),
                ],
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        title,
                        style: theme.textTheme.titleMedium?.copyWith(
                          fontWeight: FontWeight.w600,
                        ),
                      ),
                      const SizedBox(height: AppSpacing.xs),
                      Text(
                        subtitle,
                        style: theme.textTheme.bodyMedium?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                      ),
                      if (value != null) ...[
                        const SizedBox(height: AppSpacing.md),
                        ClipRRect(
                          borderRadius: BorderRadius.circular(99),
                          child: LinearProgressIndicator(
                            value: value,
                            minHeight: 6,
                            backgroundColor: scheme.surfaceContainerHighest,
                          ),
                        ),
                      ],
                    ],
                  ),
                ),
                const SizedBox(width: AppSpacing.sm),
                Icon(
                  complete ? Icons.check_circle : Icons.chevron_right,
                  color: complete ? scheme.primary : scheme.onSurfaceVariant,
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// A short bold heading that separates groups on the Academy screens.
class AcademySectionHeading extends StatelessWidget {
  const AcademySectionHeading(this.text, {super.key});
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(top: AppSpacing.md, bottom: AppSpacing.md),
    child: Semantics(
      header: true,
      child: Text(
        text,
        style: Theme.of(context).textTheme.titleMedium
            ?.copyWith(fontWeight: FontWeight.w700),
      ),
    ),
  );
}

/// A circular progress ring with a centred [label].
class AcademyProgressRing extends StatelessWidget {
  const AcademyProgressRing({
    required this.progress,
    required this.label,
    required this.color,
    super.key,
    this.size = 84,
  });

  final double progress;
  final String label;
  final Color color;
  final double size;

  @override
  Widget build(BuildContext context) => TweenAnimationBuilder<double>(
    tween: Tween<double>(begin: 0, end: progress.clamp(0.0, 1.0)),
    duration: const Duration(milliseconds: 700),
    curve: Curves.easeOutCubic,
    builder: (context, value, _) => SizedBox(
      width: size,
      height: size,
      child: CustomPaint(
        painter: _RingPainter(value: value, color: color),
        child: Center(
          child: Text(
            label,
            style: Theme.of(context).textTheme.titleMedium
                ?.copyWith(color: color, fontWeight: FontWeight.w700),
          ),
        ),
      ),
    ),
  );
}

class _RingPainter extends CustomPainter {
  const _RingPainter({required this.value, required this.color});
  final double value;
  final Color color;

  @override
  void paint(Canvas canvas, Size size) {
    const stroke = 8.0;
    final rect = Offset.zero & size;
    final arc = rect.deflate(stroke / 2);
    final track = Paint()
      ..color = color.withValues(alpha: .22)
      ..style = PaintingStyle.stroke
      ..strokeWidth = stroke;
    canvas.drawArc(arc, 0, math.pi * 2, false, track);
    if (value <= 0) return;
    final bar = Paint()
      ..color = color
      ..style = PaintingStyle.stroke
      ..strokeWidth = stroke
      ..strokeCap = StrokeCap.round;
    canvas.drawArc(arc, -math.pi / 2, math.pi * 2 * value, false, bar);
  }

  @override
  bool shouldRepaint(_RingPainter old) =>
      old.value != value || old.color != color;
}
