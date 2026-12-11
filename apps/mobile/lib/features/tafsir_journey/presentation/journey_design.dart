import 'package:material_ui/material_ui.dart';

import '../../../core/widgets/madar_surfaces.dart';
import '../domain/journey_progress.dart';
import 'journey_unit_label.dart';

Color journeyAccent(BuildContext context) =>
    Theme.of(context).brightness == Brightness.dark
    ? const Color(0xffa8d8c5)
    : const Color(0xff125649);

const _shape = RoundedRectangleBorder(
  borderRadius: BorderRadius.all(Radius.circular(22)),
);

class JourneySurface extends StatelessWidget {
  const JourneySurface({required this.child, this.padding = 20, super.key});

  final Widget child;
  final double padding;

  // The app's shared card, so the Journey matches the other sections.
  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return MadarCard(
      padding: EdgeInsets.all(padding),
      color: colors.surfaceContainerLow,
      borderColor: colors.outlineVariant.withValues(alpha: .55),
      child: child,
    );
  }
}

class JourneyHero extends StatelessWidget {
  const JourneyHero({this.onStart, super.key});

  final VoidCallback? onStart;

  @override
  Widget build(BuildContext context) {
    final typography = Theme.of(context).textTheme;
    const glow = Color(0xffefd2a2);
    return ClipRRect(
      borderRadius: const BorderRadius.all(Radius.circular(24)),
      child: Container(
        constraints: const BoxConstraints(minHeight: 214),
        color: const Color(0xff112e2a),
        child: Stack(
          alignment: Alignment.centerRight,
          children: [
            const Positioned.fill(
              child: ExcludeSemantics(
                child: Image(
                  image: AssetImage('assets/brand/tafsir-journey-hero.webp'),
                  alignment: Alignment.centerLeft,
                  fit: BoxFit.cover,
                ),
              ),
            ),
            const Positioned.fill(
              child: DecoratedBox(
                decoration: BoxDecoration(
                  gradient: LinearGradient(
                    colors: [
                      Color(0x00112e2a),
                      Color(0x99112e2a),
                      Color(0xff102d29),
                    ],
                    stops: [0.20, 0.55, 0.89],
                  ),
                ),
              ),
            ),
            Align(
              alignment: Alignment.centerRight,
              child: FractionallySizedBox(
                alignment: Alignment.centerRight,
                widthFactor: .63,
                child: Padding(
                  padding: const EdgeInsets.fromLTRB(10, 21, 22, 22),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      Text(
                        journeyText(context, 'ختمة التفسير', 'Quran tafsir'),
                        style: typography.labelLarge?.copyWith(
                          color: glow,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                      const SizedBox(height: 6),
                      Text(
                        journeyText(
                          context,
                          'رحلة مع القرآن',
                          'A Journey Through the Quran',
                        ),
                        style: typography.headlineMedium?.copyWith(
                          color: Colors.white,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      const SizedBox(height: 8),
                      Text(
                        journeyText(
                          context,
                          'اقرأ الآيات وتدبّر معانيها في ${journeyNumber(context, journeyUnitCount)} وحدة.',
                          'Read and reflect across $journeyUnitCount study units.',
                        ),
                        style: typography.bodyMedium?.copyWith(
                          color: const Color(0xffdbe8df),
                          height: 1.5,
                        ),
                      ),
                      if (onStart != null) ...[
                        const SizedBox(height: 15),
                        FilledButton(
                          style: FilledButton.styleFrom(
                            backgroundColor: glow,
                            foregroundColor: const Color(0xff24291d),
                          ),
                          onPressed: onStart,
                          child: Text(
                            journeyText(
                              context,
                              'ابدأ الرحلة',
                              'Start journey',
                            ),
                          ),
                        ),
                      ],
                    ],
                  ),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class JourneySectionHeading extends StatelessWidget {
  const JourneySectionHeading({required this.title, this.trailing, super.key});

  final String title;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) => Row(
    children: [
      Expanded(
        child: Semantics(
          header: true,
          child: Text(
            title,
            style: Theme.of(context).textTheme.titleLarge
                ?.copyWith(fontWeight: FontWeight.w800),
          ),
        ),
      ),
      if (trailing != null) ...[const SizedBox(width: 8), trailing!],
    ],
  );
}

class JourneyUnitCard extends StatelessWidget {
  const JourneyUnitCard({
    required this.order,
    required this.title,
    required this.range,
    required this.onOpen,
    this.opening,
    this.completed = false,
    this.current = false,
    super.key,
  });

  final int order;
  final String title;
  final String range;

  /// The opening words of the unit's first verse, from the Mushaf text.
  final String? opening;
  final VoidCallback onOpen;
  final bool completed;
  final bool current;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final accent = journeyAccent(context);
    final number = journeyUnitNumber(context, order);
    final status = completed
        ? journeyText(context, 'مكتملة', 'Completed')
        : current
        ? journeyText(context, 'قيد القراءة', 'In progress')
        : null;
    return Material(
      color: current
          ? Color.alphaBlend(accent.withValues(alpha: .07), colors.surface)
          : colors.surfaceContainerLow,
      shape: _shape.copyWith(
        side: BorderSide(
          color: current
              ? accent.withValues(alpha: .45)
              : colors.outlineVariant,
        ),
      ),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: onOpen,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 15),
          child: Row(
            children: [
              DecoratedBox(
                decoration: BoxDecoration(
                  color: accent.withValues(alpha: .1),
                  borderRadius: BorderRadius.circular(14),
                ),
                child: SizedBox(
                  width: 45,
                  height: 48,
                  child: Icon(
                    completed ? Icons.check_rounded : Icons.menu_book_rounded,
                    color: accent,
                    size: 22,
                  ),
                ),
              ),
              const SizedBox(width: 13),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      status == null
                          ? number
                          : journeyJoin(context, [number, status]),
                      style: theme.textTheme.labelMedium?.copyWith(
                        color: accent,
                      ),
                    ),
                    const SizedBox(height: 3),
                    Text(
                      title,
                      style: theme.textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    if (opening case final words? when words.isNotEmpty) ...[
                      const SizedBox(height: 3),
                      Text(
                        '«$words»',
                        textDirection: TextDirection.rtl,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: theme.textTheme.bodyMedium?.copyWith(
                          fontFamily: 'AmiriQuran',
                          height: 1.6,
                        ),
                      ),
                    ],
                    const SizedBox(height: 3),
                    Text(
                      range,
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: colors.onSurfaceVariant,
                        height: 1.45,
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 4),
              Icon(Icons.chevron_right_rounded, color: accent),
            ],
          ),
        ),
      ),
    );
  }
}
