import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';

/// Arabic or English wording by the app's language.
String journeyCopy(BuildContext context, String ar, String en) =>
    Localizations.localeOf(context).languageCode == 'ar' ? ar : en;

/// A titled part of a session or unit page, such as the general meaning or
/// a reflection. Shared by every journey so their pages read alike.
class JourneySection extends StatelessWidget {
  const JourneySection({
    required this.title,
    required this.icon,
    required this.child,
    this.initiallyExpanded = true,
    this.onOpen,
    super.key,
  });

  final String title;
  final IconData icon;
  final Widget child;
  final bool initiallyExpanded;

  /// Called the first time the learner opens a folded section.
  final VoidCallback? onOpen;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(bottom: AppSpacing.sm),
    child: MadarCard(
      padding: EdgeInsets.zero,
      child: ExpansionTile(
        shape: const Border(),
        collapsedShape: const Border(),
        tilePadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 2),
        childrenPadding: const EdgeInsets.symmetric(horizontal: 16),
        leading: MadarRowIcon(icon, category: MadarCategory.quran),
        title: Text(
          title,
          style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w600),
        ),
        initiallyExpanded: initiallyExpanded,
        expandedCrossAxisAlignment: CrossAxisAlignment.stretch,
        onExpansionChanged: (open) {
          if (open) onOpen?.call();
        },
        children: [
          Padding(
            padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
            child: child,
          ),
        ],
      ),
    ),
  );
}

/// Reviewed prose shown as given, selectable for copying.
class JourneyProse extends StatelessWidget {
  const JourneyProse(this.text, {super.key});

  final String text;

  @override
  Widget build(BuildContext context) => SelectableText(
    text,
    style: Theme.of(context).textTheme.bodyLarge?.copyWith(height: 1.7),
  );
}

/// Words and their meanings, each as one row.
class JourneyVocabularyList extends StatelessWidget {
  const JourneyVocabularyList({required this.items, super.key});

  final List<({String term, String meaning})> items;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final item in items)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: AppSpacing.xs),
            child: Semantics(
              label: '${item.term}: ${item.meaning}',
              excludeSemantics: true,
              child: Text.rich(
                TextSpan(
                  children: [
                    TextSpan(
                      text: item.term,
                      style: theme.textTheme.bodyLarge?.copyWith(
                        fontWeight: FontWeight.w800,
                        color: theme.colorScheme.primary,
                      ),
                    ),
                    const TextSpan(text: '  '),
                    TextSpan(text: item.meaning),
                  ],
                ),
                style: theme.textTheme.bodyLarge?.copyWith(height: 1.6),
              ),
            ),
          ),
      ],
    );
  }
}

/// Shown in place of a part whose content is not available to this
/// learner, such as a record still in review. It never says what the
/// missing part would have contained.
class JourneyPartUnavailable extends StatelessWidget {
  const JourneyPartUnavailable({super.key});

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
    child: Row(
      children: [
        Icon(
          Icons.hourglass_empty_rounded,
          size: 18,
          color: Theme.of(context).colorScheme.onSurfaceVariant,
        ),
        const SizedBox(width: AppSpacing.sm),
        Expanded(
          child: Text(
            journeyCopy(
              context,
              'هذا الجزء غير متاح بعد.',
              'This part is not available yet.',
            ),
            style: Theme.of(context).textTheme.bodyMedium?.copyWith(
              color: Theme.of(context).colorScheme.onSurfaceVariant,
            ),
          ),
        ),
      ],
    ),
  );
}
