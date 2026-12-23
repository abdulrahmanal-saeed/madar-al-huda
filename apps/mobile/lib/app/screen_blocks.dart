import 'dart:async';

import 'package:flutter/rendering.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_config_controller.dart';
import '../core/config/m3_icons.dart';
import '../core/config/m3_layout.dart';
import '../core/config/m3_runtime_scope.dart';
import '../core/content/app_settings.dart';
import '../core/routing/app_routes.dart';
import '../core/theme/app_look.dart';
import '../core/theme/app_tokens.dart';
import '../core/widgets/madar_surfaces.dart';
import '../features/academy/data/academy_data.dart';
import '../features/home/presentation/campaign_banners.dart';
import '../features/journeys/application/journeys_catalog.dart';
import '../features/journeys/domain/journey_enrollment.dart';
import '../features/journeys/presentation/journeys_screens.dart';
import '../features/worship/presentation/daily_reading_card.dart';
import 'season_view.dart';

/// Where the blocks of a screen stand around its own content (`main`).
enum BlockSide { before, after }

/// The published blocks of a library, worship or academy screen on one side of
/// what the screen has always shown. That content itself is never moved in the
/// tree, so a new arrangement keeps its state and the reader's place.
class ScreenBlocks extends ConsumerStatefulWidget {
  const ScreenBlocks(
    this.screen,
    this.side, {
    super.key,
    this.clock = DateTime.now,
  });

  final M3Screen screen;
  final BlockSide side;
  final DateTime Function() clock;

  @override
  ConsumerState<ScreenBlocks> createState() => _ScreenBlocksState();
}

class _ScreenBlocksState extends ConsumerState<ScreenBlocks> {
  Timer? _timer;
  late final AppLifecycleListener _life = AppLifecycleListener(
    onResume: () => setState(() {}),
  );

  @override
  void initState() {
    super.initState();
    _life;
  }

  @override
  void dispose() {
    _timer?.cancel();
    _life.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final all = M3RuntimeScope.runtimeOf(context)?.layouts[widget.screen];
    if (all == null) {
      _timer?.cancel();
      _timer = null;
      return const SizedBox.shrink();
    }
    // Only conditions of an hour or a day need a clock.
    if (all.any((block) => block.all.any((b) => b.when != null))) {
      _timer ??= Timer.periodic(const Duration(seconds: 30), (_) {
        if (TickerMode.valuesOf(context).enabled) setState(() {});
      });
    }
    final now = layoutNow(ref, widget.clock());
    final main = all.indexWhere((block) => block.type == 'main');
    final before = widget.side == BlockSide.before;
    final blocks = [
      for (final block in before ? all.take(main) : all.skip(main + 1))
        ?screenBlock(context, ref, block, now),
    ];
    if (blocks.isEmpty) return const SizedBox.shrink();
    return Padding(
      padding: EdgeInsets.only(
        top: before ? 0 : AppSpacing.lg,
        bottom: before ? AppSpacing.lg : 0,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          for (final (index, block) in blocks.indexed)
            index == 0 ? block : GapAbove(gap: AppSpacing.lg, child: block),
        ],
      ),
    );
  }
}

/// One block of the shared kinds, or null when there is nothing to show: its
/// hour has not come, its page is closed, or its content is not here.
Widget? screenBlock(
  BuildContext context,
  WidgetRef ref,
  M3Block block,
  DateTime now,
) {
  final child = _Blocks(context, ref, now).build(block);
  return child == null
      ? null
      : KeyedSubtree(key: ValueKey('block-${block.id}'), child: child);
}

class _Blocks {
  _Blocks(this.context, this.ref, this.now)
    : arabic = Localizations.localeOf(context).languageCode == 'ar',
      scale = MediaQuery.textScalerOf(context).scale(16) / 16;

  final BuildContext context;
  final WidgetRef ref;
  final DateTime now;
  final bool arabic;
  final double scale;

  ColorScheme get scheme => Theme.of(context).colorScheme;

  bool open(String route) {
    final runtime = M3RuntimeScope.runtimeOf(context);
    return runtime == null ||
        runtime.isRouteAllowed(
          route,
          context: ref.read(m3ClientContextProvider),
          now: DateTime.now(),
          installId: ref.read(m3ConfigControllerProvider).installId,
        );
  }

  (Color?, Color?) colors(M3Surface surface) => switch (surface) {
    M3Surface.none => (null, null),
    M3Surface.soft => (scheme.surfaceContainerHigh, scheme.onSurface),
    M3Surface.accent => (scheme.primaryContainer, scheme.onPrimaryContainer),
  };

  Widget? build(M3Block block, {bool narrow = false}) {
    if (!block.isOpen(now)) return null;
    final target = block.target;
    if (target != null && !open(target)) return null;
    return switch (block.type) {
      'link' => _link(block, narrow: narrow),
      'banner' => _banner(block),
      'journey' => _journey(target!, fill: narrow),
      'khatma' =>
        open(AppRoutes.dailyReading) ? KhatmaCard(clock: () => now) : null,
      'lesson' => _lesson(block, narrow: narrow),
      'grid' => _grid(block),
      'row' || 'lessons' => _row(block),
      _ => null,
    };
  }

  Widget _link(M3Block block, {required bool narrow}) => _LinkCard(
    icon: m3Icons[block.icon]?.$1,
    title: block.title(arabic: arabic),
    body: block.body(arabic: arabic),
    route: block.target!,
    narrow: narrow,
    colors: colors(block.surface),
  );

  Widget _banner(M3Block block) {
    final (color, ink) = colors(block.surface);
    return BannerCard(
      title: block.title(arabic: arabic),
      body: block.body(arabic: arabic),
      picture: block.picture,
      crop: block.crop,
      route: block.target!,
      color: color,
      ink: ink,
    );
  }

  Widget? _journey(String target, {required bool fill}) {
    if (!journeysHomeEnabled) return null;
    final id = Uri.decodeComponent(target.split('/').last);
    final summary = readJourneySummaries(ref)
        .where(
          (s) => s.entry.id == id && s.state != JourneyEnrollmentState.archived,
        )
        .firstOrNull;
    return summary == null
        ? null
        : JourneyHomeCard(summary: summary, fill: fill, portrait: fill);
  }

  /// The lesson's own published title, unless the dashboard gave another. A
  /// lesson that is no longer published disappears instead of opening nothing.
  Widget? _lesson(M3Block block, {required bool narrow}) {
    if (!ref.watch(appSettingsProvider).academyEnabled) return null;
    final catalog = ref.watch(academyCatalogProvider).asData?.value;
    final id = Uri.decodeComponent(block.target!.split('/').last);
    final lesson = catalog?.lessons[id];
    if (catalog != null && !catalog.isEmpty && lesson == null) return null;
    final own = block.title(arabic: arabic);
    final title = own.isNotEmpty
        ? own
        : lesson?.title?.forLanguage(arabic ? 'ar' : 'en');
    if (title == null) return null;
    return _LinkCard(
      icon: m3Icons['school']!.$1,
      title: title,
      route: block.target!,
      narrow: narrow,
      colors: colors(block.surface),
    );
  }

  Widget? _grid(M3Block block) {
    final items = [
      for (final item in block.items)
        if (item.isOpen(now) && open(item.target!)) item,
    ];
    if (items.isEmpty) return null;
    final (_, ink) = colors(block.surface);
    return _group(
      block,
      LayoutBuilder(
        builder: (context, box) {
          const gap = 6.0;
          final columns = block.columns;
          final width = ((box.maxWidth - gap * (columns - 1)) / columns)
              .floorToDouble();
          // One column, a narrow screen or large text: a plain list.
          if (columns == 1 || width < 72 * scale) {
            return Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: AppSpacing.sm,
              children: [
                for (final item in items)
                  KeyedSubtree(
                    key: ValueKey('block-${item.id}'),
                    child: _link(item, narrow: false),
                  ),
              ],
            );
          }
          final theme = Theme.of(context);
          return Theme(
            data: ink == null
                ? theme
                : theme.copyWith(
                    colorScheme: theme.colorScheme.copyWith(onSurface: ink),
                  ),
            child: Wrap(
              spacing: gap,
              runSpacing: AppSpacing.sm,
              children: [
                for (final item in items)
                  SizedBox(
                    key: ValueKey('block-${item.id}'),
                    width: width,
                    child: Builder(
                      builder: (context) => MadarToolTile(
                        icon: m3Icons[item.icon ?? 'star']!.$1,
                        label: item.title(arabic: arabic),
                        category: _category(item.target!),
                        onTap: () => openHomeRoute(context, item.target!),
                      ),
                    ),
                  ),
              ],
            ),
          );
        },
      ),
    );
  }

  /// The least width a kind can be read at, before the text scale.
  static double _least(String type) => switch (type) {
    'khatma' => 280,
    'grid' || 'lessons' => 220,
    'journey' => 148,
    _ => 132,
  };

  Widget? _row(M3Block block) {
    final items = [
      for (final item in block.items)
        if (build(item) != null) item,
    ];
    if (items.isEmpty) return null;
    final columns = block.columns;
    final least = items
        .map((item) => _least(item.type))
        .reduce((a, b) => a > b ? a : b);
    // Cards of one height side by side; the others measure themselves.
    final level = items.every(
      (item) =>
          const {'link', 'banner', 'journey', 'lesson'}.contains(item.type),
    );
    Widget cell(M3Block item, {required bool narrow}) => KeyedSubtree(
      key: ValueKey('block-${item.id}'),
      child: build(item, narrow: narrow)!,
    );
    return _group(
      block,
      LayoutBuilder(
        builder: (context, box) {
          final width =
              (box.maxWidth - AppSpacing.sm * (columns - 1)) / columns;
          if (columns == 1 || width < least * scale) {
            return Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: AppSpacing.sm,
              children: [for (final item in items) cell(item, narrow: false)],
            );
          }
          Widget line(int start) {
            final row = Row(
              crossAxisAlignment: level
                  ? CrossAxisAlignment.stretch
                  : CrossAxisAlignment.start,
              spacing: AppSpacing.sm,
              children: [
                for (var i = start; i < start + columns; i++)
                  Expanded(
                    child: i < items.length
                        ? cell(items[i], narrow: level)
                        : const SizedBox.shrink(),
                  ),
              ],
            );
            return level ? IntrinsicHeight(child: row) : row;
          }

          return Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            spacing: AppSpacing.sm,
            children: [for (var i = 0; i < items.length; i += columns) line(i)],
          );
        },
      ),
    );
  }

  /// The title and text of a group over its items, on its background.
  Widget _group(M3Block block, Widget child) {
    final theme = Theme.of(context);
    final (color, ink) = colors(block.surface);
    final title = block.title(arabic: arabic);
    final body = block.body(arabic: arabic);
    final column = Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      spacing: AppSpacing.sm,
      children: [
        if (title.isNotEmpty)
          Semantics(
            header: true,
            child: Text(
              title,
              style: theme.textTheme.titleMedium?.copyWith(
                fontSize: 16,
                fontWeight: FontWeight.w600,
                color: ink,
              ),
            ),
          ),
        if (body.isNotEmpty)
          Text(
            body,
            style: theme.textTheme.bodyMedium?.copyWith(
              color: ink ?? theme.colorScheme.onSurfaceVariant,
            ),
          ),
        child,
      ],
    );
    return color == null
        ? column
        : DecoratedBox(
            decoration: BoxDecoration(
              color: color,
              borderRadius: context.corners(18),
            ),
            child: Padding(
              padding: const EdgeInsets.all(AppSpacing.md),
              child: column,
            ),
          );
  }
}

MadarCategory _category(String route) => switch (route) {
  _
      when route.startsWith(AppRoutes.quran) ||
          route == AppRoutes.dailyReading ||
          route == AppRoutes.memorize =>
    MadarCategory.quran,
  _ when route.startsWith(AppRoutes.adhkar) || route == AppRoutes.tasbih =>
    MadarCategory.adhkar,
  _ when route.startsWith(AppRoutes.academy) || route == AppRoutes.qibla =>
    MadarCategory.academy,
  _ => MadarCategory.library,
};

class _LinkCard extends StatelessWidget {
  const _LinkCard({
    required this.icon,
    required this.title,
    required this.route,
    required this.narrow,
    required this.colors,
    this.body = '',
  });

  final IconData? icon;
  final String title;
  final String body;
  final String route;

  /// Beside another card: the symbol stands over the words.
  final bool narrow;
  final (Color?, Color?) colors;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final (color, ink) = colors;
    final words = Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      spacing: 4,
      children: [
        Text(title, style: theme.textTheme.titleSmall?.copyWith(color: ink)),
        if (body.isNotEmpty)
          Text(
            body,
            style: theme.textTheme.bodySmall?.copyWith(
              color: ink ?? theme.colorScheme.onSurfaceVariant,
            ),
          ),
      ],
    );
    final badge = icon == null
        ? null
        : MadarRowIcon(icon!, category: _category(route));
    return Semantics(
      button: true,
      child: MadarCard(
        color: color,
        padding: const EdgeInsets.all(AppSpacing.md),
        onTap: () => openHomeRoute(context, route),
        child: narrow
            ? Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                spacing: AppSpacing.sm,
                children: [?badge, words],
              )
            : Row(
                spacing: AppSpacing.md,
                children: [
                  ?badge,
                  Expanded(child: words),
                  Icon(
                    Icons.chevron_right,
                    color: ink ?? theme.colorScheme.onSurfaceVariant,
                  ),
                ],
              ),
      ),
    );
  }
}

/// Space above [child], and none when the child shows nothing: a section that
/// hides itself leaves no hole.
class GapAbove extends SingleChildRenderObjectWidget {
  const GapAbove({required this.gap, required Widget super.child, super.key});

  final double gap;

  @override
  RenderObject createRenderObject(BuildContext context) => _RenderGapAbove(gap);

  @override
  void updateRenderObject(
    BuildContext context,
    // The render object is private to this widget.
    // ignore: library_private_types_in_public_api
    _RenderGapAbove renderObject,
  ) => renderObject.gap = gap;
}

class _RenderGapAbove extends RenderShiftedBox {
  _RenderGapAbove(this._gap) : super(null);

  double _gap;
  set gap(double value) {
    if (value == _gap) return;
    _gap = value;
    markNeedsLayout();
  }

  Size _with(Size child) =>
      child.height == 0 ? child : Size(child.width, child.height + _gap);

  @override
  Size computeDryLayout(BoxConstraints constraints) => constraints.constrain(
    _with(child!.getDryLayout(constraints.loosenHeight())),
  );

  @override
  void performLayout() {
    child!.layout(constraints.loosenHeight(), parentUsesSize: true);
    final wanted = _with(child!.size);
    (child!.parentData! as BoxParentData).offset = Offset(
      0,
      wanted.height - child!.size.height,
    );
    size = constraints.constrain(wanted);
  }
}

extension on BoxConstraints {
  BoxConstraints loosenHeight() => copyWith(minHeight: 0);
}
