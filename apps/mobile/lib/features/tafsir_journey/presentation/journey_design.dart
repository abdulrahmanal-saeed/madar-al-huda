import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_look.dart';
import '../../../core/widgets/fit_longest_word.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../domain/journey_progress.dart';
import 'journey_unit_label.dart';

Color journeyAccent(BuildContext context) =>
    Theme.of(context).brightness == Brightness.dark
    ? const Color(0xffc9bcff)
    : const Color(0xff3b2c8f);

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
  const JourneyHero({this.onStart, this.actionLabel, super.key});

  final VoidCallback? onStart;

  /// The button's words; «Start journey» when left out.
  final String? actionLabel;

  @override
  Widget build(BuildContext context) => JourneyBanner(
    image: const AssetImage('assets/brand/tafsir-journey-hero.webp'),
    label: Text(journeyText(context, 'ختمة التفسير', 'Quran tafsir')),
    title: journeyText(
      context,
      'رحلة مع القرآن',
      'A Journey Through the Quran',
    ),
    description: Text(
      journeyText(
        context,
        'اقرأ الآيات وتدبّر معانيها في ${journeyNumber(context, journeyUnitCount)} وحدة.',
        'Read and reflect across $journeyUnitCount study units.',
      ),
    ),
    onStart: onStart,
    actionLabel:
        actionLabel ?? journeyText(context, 'ابدأ الرحلة', 'Start journey'),
  );
}

/// Both covers place the scene on the left and reserve the right for live text.
class JourneyBanner extends StatelessWidget {
  const JourneyBanner({
    required this.image,
    required this.label,
    required this.title,
    required this.description,
    required this.actionLabel,
    this.portrait = false,
    this.onStart,
    this.fallback,
    super.key,
  });

  final ImageProvider image;

  /// Drawn when [image] cannot be loaded; without it the card keeps its ink
  /// background, so the words stay readable.
  final AssetImage? fallback;
  final bool portrait;
  final Widget label;
  final String title;
  final Widget description;
  final String actionLabel;
  final VoidCallback? onStart;

  @override
  Widget build(BuildContext context) {
    final typography = Theme.of(context).textTheme;
    const glow = Color(0xffefd2a2);
    const ink = Color(0xff1e1747);
    final art = Image(
      image: image,
      excludeFromSemantics: true,
      alignment: Alignment.centerLeft,
      fit: BoxFit.cover,
      errorBuilder: (_, _, _) => switch (fallback) {
        final spare? => Image(
          image: spare,
          excludeFromSemantics: true,
          alignment: Alignment.centerLeft,
          fit: BoxFit.cover,
        ),
        null => const SizedBox.expand(),
      },
    );
    final button = FilledButton(
      style: FilledButton.styleFrom(
        backgroundColor: glow,
        foregroundColor: const Color(0xff1f1650),
        padding: portrait ? const EdgeInsets.symmetric(horizontal: 6) : null,
        minimumSize: portrait ? const Size(64, 40) : null,
      ),
      onPressed: onStart,
      child: Text(actionLabel, textAlign: TextAlign.center),
    );
    // On a narrow half-row the photograph sits above the text. Keep the
    // artwork out of the title and anchor both actions to the same baseline.
    if (portrait) {
      return ClipRRect(
        borderRadius: context.corners(18),
        child: ColoredBox(
          color: ink,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              SizedBox(
                height: 112,
                child: Stack(
                  fit: StackFit.expand,
                  children: [
                    art,
                    const DecoratedBox(
                      decoration: BoxDecoration(
                        gradient: LinearGradient(
                          begin: Alignment.topCenter,
                          end: Alignment.bottomCenter,
                          colors: [Color(0x001e1747), ink],
                          stops: [.65, 1],
                        ),
                      ),
                    ),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 6),
                child: DefaultTextStyle.merge(
                  textAlign: TextAlign.center,
                  style: typography.labelMedium?.copyWith(
                    color: glow,
                    fontWeight: FontWeight.w700,
                  ),
                  child: label,
                ),
              ),
              const SizedBox(height: 4),
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 6),
                child: FitLongestWord(
                  child: Text(
                    title,
                    textAlign: TextAlign.center,
                    style: typography.titleMedium?.copyWith(
                      color: Colors.white,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
              ),
              const SizedBox(height: 4),
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 8),
                child: DefaultTextStyle.merge(
                  textAlign: TextAlign.center,
                  style: typography.bodySmall?.copyWith(
                    color: const Color(0xffe4def8),
                  ),
                  child: description,
                ),
              ),
              const Spacer(),
              if (onStart != null)
                Padding(padding: const EdgeInsets.all(10), child: button),
            ],
          ),
        ),
      );
    }
    return ClipRRect(
      borderRadius: const BorderRadius.all(Radius.circular(24)),
      child: Container(
        constraints: const BoxConstraints(minHeight: 214),
        color: ink,
        child: Stack(
          alignment: Alignment.centerRight,
          children: [
            Positioned.fill(child: art),
            const Positioned.fill(
              child: DecoratedBox(
                decoration: BoxDecoration(
                  gradient: LinearGradient(
                    colors: [
                      Color(0x001e1747),
                      Color(0xb81e1747),
                      Color(0xff1e1747),
                    ],
                    stops: [0.18, 0.46, 0.89],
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
                      DefaultTextStyle.merge(
                        style: typography.labelLarge?.copyWith(
                          color: glow,
                          fontWeight: FontWeight.w700,
                        ),
                        child: label,
                      ),
                      const SizedBox(height: 6),
                      FitLongestWord(
                        child: Text(
                          title,
                          style: typography.headlineMedium?.copyWith(
                            color: Colors.white,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                      ),
                      const SizedBox(height: 8),
                      DefaultTextStyle.merge(
                        style: typography.bodyMedium?.copyWith(
                          color: const Color(0xffe4def8),
                          height: 1.5,
                        ),
                        child: description,
                      ),
                      if (onStart != null) ...[
                        const SizedBox(height: 15),
                        button,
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
            style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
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
    final tint = MadarCategory.quran.colors(theme.brightness);
    final lit = completed || current;
    final status = completed
        ? journeyText(context, 'مكتملة', 'Completed')
        : current
        ? journeyText(context, 'قيد القراءة', 'In progress')
        : null;
    return MadarCard(
      onTap: onOpen,
      color: current ? tint.background.withValues(alpha: .55) : null,
      borderColor: current ? tint.foreground.withValues(alpha: .35) : null,
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
      child: Row(
        children: [
          MadarBadge(
            icon: completed ? Icons.check_rounded : Icons.menu_book_rounded,
            size: 40,
            background: lit ? tint.background : colors.surfaceContainer,
            foreground: lit ? tint.foreground : colors.onSurfaceVariant,
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  journeyUnitNumber(context, order),
                  style: theme.textTheme.labelMedium?.copyWith(
                    color: colors.onSurfaceVariant,
                  ),
                ),
                const SizedBox(height: 2),
                Text(
                  title,
                  style: const TextStyle(
                    fontSize: 15,
                    fontWeight: FontWeight.w600,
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
                const SizedBox(height: 2),
                Text(
                  range,
                  style: TextStyle(
                    fontSize: 12.5,
                    color: colors.onSurfaceVariant,
                    height: 1.45,
                  ),
                ),
              ],
            ),
          ),
          if (status != null) ...[
            const SizedBox(width: 8),
            MadarPill(
              status,
              background: tint.background,
              foreground: tint.foreground,
            ),
          ],
        ],
      ),
    );
  }
}
