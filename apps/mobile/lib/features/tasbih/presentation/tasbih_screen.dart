import 'package:flutter/semantics.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/theme/brand_colors.dart';
import '../../../core/widgets/madar_panel.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../application/tasbih_controller.dart';

/// A large tap target that counts remembrance, with a light vibration on
/// every count and a stronger one when the goal is reached.
class TasbihScreen extends ConsumerWidget {
  const TasbihScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final state = ref.watch(tasbihProvider);
    final controller = ref.read(tasbihProvider.notifier);
    final phrase = tasbihPhrases[state.phrase];
    final progress = state.goal == 0
        ? null
        : (state.count / state.goal).clamp(0.0, 1.0);

    void count() {
      final reached = controller.increment();
      if (reached) {
        HapticFeedback.heavyImpact();
        SemanticsService.sendAnnouncement(
          View.of(context),
          l10n.tasbihDone,
          Directionality.of(context),
        );
      } else {
        HapticFeedback.selectionClick();
      }
    }

    return Scaffold(
      appBar: AppBar(
        title: Text(l10n.tasbihTitle),
        actions: [
          IconButton(
            key: const ValueKey('tasbih-reset'),
            tooltip: l10n.tasbihReset,
            onPressed: state.count == 0 ? null : controller.reset,
            icon: const Icon(Icons.restart_alt),
          ),
        ],
      ),
      body: MadarBackdrop(
        child: SafeArea(
          child: Column(
            children: [
              SizedBox(
                height: 56,
                child: ListView(
                  scrollDirection: Axis.horizontal,
                  padding: const EdgeInsets.symmetric(
                    horizontal: AppSpacing.lg,
                  ),
                  children: [
                    for (final (index, item) in tasbihPhrases.indexed)
                      Padding(
                        padding: const EdgeInsetsDirectional.only(
                          end: AppSpacing.sm,
                        ),
                        child: ChoiceChip(
                          label: Text(
                            item == null
                                ? l10n.tasbihFree
                                : (language == 'ar' ? item.ar : item.en),
                          ),
                          selected: state.phrase == index,
                          onSelected: (_) => controller.choosePhrase(index),
                        ),
                      ),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: AppSpacing.lg),
                child: Wrap(
                  key: const ValueKey('tasbih-goal'),
                  alignment: WrapAlignment.center,
                  spacing: 6,
                  children: [
                    for (final goal in tasbihGoals)
                      ChoiceChip(
                        showCheckmark: false,
                        label: Text(
                          goal == 0 ? l10n.tasbihNoGoal : number(goal),
                        ),
                        selected: state.goal == goal,
                        onSelected: (_) => controller.chooseGoal(goal),
                      ),
                  ],
                ),
              ),
              Expanded(
                child: Semantics(
                  button: true,
                  label: l10n.tasbihTap,
                  value: l10n.tasbihCount(number(state.count)),
                  excludeSemantics: true,
                  child: InkWell(
                    key: const ValueKey('tasbih-tap'),
                    onTap: count,
                    child: Center(
                      child: SingleChildScrollView(
                        child: Column(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            if (phrase != null)
                              Padding(
                                padding: const EdgeInsets.all(AppSpacing.lg),
                                child: Text(
                                  phrase.ar,
                                  textAlign: TextAlign.center,
                                  textDirection: TextDirection.rtl,
                                  style: const TextStyle(
                                    fontFamily: AppTheme.quranFontFamily,
                                    fontSize: 30,
                                    height: 1.8,
                                  ),
                                ),
                              ),
                            SizedBox.square(
                              dimension: 220,
                              child: Stack(
                                alignment: Alignment.center,
                                children: [
                                  SizedBox.expand(
                                    child: CircularProgressIndicator(
                                      value: progress ?? 0,
                                      strokeWidth: 10,
                                      backgroundColor:
                                          scheme.surfaceContainerHigh,
                                      color: state.reachedGoal
                                          ? scheme.secondary
                                          : scheme.primary,
                                    ),
                                  ),
                                  Padding(
                                    padding: const EdgeInsets.all(19),
                                    child: DecoratedBox(
                                      decoration: BoxDecoration(
                                        shape: BoxShape.circle,
                                        gradient: RadialGradient(
                                          center: const Alignment(-.45, -.45),
                                          colors: [
                                            scheme.surfaceContainerLow,
                                            scheme.surfaceContainerHighest,
                                          ],
                                        ),
                                        border: Border.all(
                                          color: scheme.outlineVariant,
                                        ),
                                      ),
                                      child: const SizedBox.expand(),
                                    ),
                                  ),
                                  Column(
                                    mainAxisSize: MainAxisSize.min,
                                    children: [
                                      Text(
                                        bigFigure(number(state.count)),
                                        semanticsLabel: number(state.count),
                                        key: const ValueKey('tasbih-count'),
                                        style: theme.textTheme.displayLarge
                                            ?.copyWith(
                                              fontSize: 65,
                                              fontWeight: FontWeight.w800,
                                              fontFeatures: const [
                                                FontFeature.tabularFigures(),
                                              ],
                                            ),
                                      ),
                                      if (state.goal > 0)
                                        Text(
                                          state.reachedGoal
                                              ? l10n.tasbihDone
                                              : '/ ${number(state.goal)}',
                                          style: theme.textTheme.titleMedium,
                                        ),
                                    ],
                                  ),
                                ],
                              ),
                            ),
                            const SizedBox(height: AppSpacing.xl),
                            const _TasbihBeads(),
                            const SizedBox(height: AppSpacing.lg),
                            Text(
                              l10n.tasbihTap,
                              style: theme.textTheme.bodyMedium?.copyWith(
                                color: scheme.onSurfaceVariant,
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                  ),
                ),
              ),
              Padding(
                padding: const EdgeInsets.fromLTRB(
                  AppSpacing.lg,
                  AppSpacing.sm,
                  AppSpacing.lg,
                  AppSpacing.lg,
                ),
                child: Row(
                  children: [
                    Expanded(
                      child: _Stat(
                        key: const ValueKey('tasbih-today'),
                        value: number(state.today),
                        label: l10n.tasbihStatToday,
                        semantics: l10n.tasbihToday(number(state.today)),
                        color: scheme.primary,
                      ),
                    ),
                    const SizedBox(width: AppSpacing.sm),
                    Expanded(
                      child: _Stat(
                        key: const ValueKey('tasbih-total'),
                        value: number(state.total),
                        label: l10n.tasbihStatTotal,
                        color: scheme.secondary,
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// A count with its label, in a small card.
class _Stat extends StatelessWidget {
  const _Stat({
    required this.value,
    required this.label,
    required this.color,
    this.semantics,
    super.key,
  });

  final String value;
  final String label;
  final Color color;
  final String? semantics;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Semantics(
      label: semantics,
      excludeSemantics: semantics != null,
      child: MadarCard(
        padding: const EdgeInsets.symmetric(vertical: 10, horizontal: 12),
        child: Column(
          children: [
            Text(
              bigFigure(value),
              semanticsLabel: value,
              style: theme.textTheme.titleLarge
                  ?.merge(AppTheme.headingStyle(FontWeight.w800))
                  .copyWith(color: color),
            ),
            Text(
              label,
              style: theme.textTheme.bodySmall?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _TasbihBeads extends StatelessWidget {
  const _TasbihBeads();

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return ExcludeSemantics(
      child: SizedBox(
        width: 290,
        height: 46,
        child: Stack(
          alignment: Alignment.center,
          children: [
            Divider(color: scheme.outlineVariant, thickness: 2),
            Row(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                for (final (index, size) in [
                  32.0,
                  38.0,
                  44.0,
                  38.0,
                  32.0,
                ].indexed)
                  Container(
                    width: size,
                    height: size,
                    margin: const EdgeInsets.symmetric(horizontal: 2),
                    decoration: BoxDecoration(
                      shape: BoxShape.circle,
                      gradient: RadialGradient(
                        center: const Alignment(-.42, -.42),
                        colors: BrandColors.beadShades(
                          index == 2 ? scheme.primary : scheme.secondary,
                        ),
                        stops: const [0, .43, 1],
                      ),
                      boxShadow: [
                        BoxShadow(
                          color: Colors.black.withValues(alpha: .2),
                          blurRadius: 8,
                          offset: const Offset(0, 4),
                        ),
                      ],
                    ),
                  ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
