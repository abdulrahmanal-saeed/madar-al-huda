import 'package:material_ui/material_ui.dart';

import '../theme/app_look.dart';
import '../theme/app_theme.dart';
import '../theme/app_tokens.dart';
import 'fit_longest_word.dart';
import 'madar_surfaces.dart';

/// Body text for long reading (articles, fiqh, episode texts): the reading
/// typeface for Arabic, a generous line height, and the user's text size.
TextStyle readingBodyStyle(BuildContext context, {double scale = 1}) {
  final theme = Theme.of(context);
  final arabic = Localizations.localeOf(context).languageCode == 'ar';
  return (theme.textTheme.bodyLarge ?? const TextStyle()).copyWith(
    fontFamily: arabic ? AppTheme.readingFontFamily : null,
    fontSize: (arabic ? 19 : 17) * scale,
    height: arabic ? 1.9 : 1.65,
    color: theme.colorScheme.onSurface,
  );
}

/// The banner at the top of a library section: icon, title, a short line
/// about it and, optionally, a count.
class SectionHero extends StatelessWidget {
  const SectionHero({
    required this.icon,
    required this.title,
    required this.subtitle,
    this.stat,
    this.footer,
    super.key,
  });

  final IconData icon;
  final String title;
  final String subtitle;

  /// A short figure such as «١٢ مسألة».
  final String? stat;
  final Widget? footer;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final hero = madarHeroColors(context);
    return DecoratedBox(
      decoration: BoxDecoration(
        borderRadius: context.corners(AppRadii.xl),
        gradient: LinearGradient(
          begin: AlignmentDirectional.topStart,
          end: AlignmentDirectional.bottomEnd,
          colors: [hero.start, hero.end],
        ),
      ),
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: DefaultTextStyle.merge(
          style: TextStyle(color: hero.ink),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Container(
                    width: 46,
                    height: 46,
                    decoration: BoxDecoration(
                      color: hero.ink.withValues(alpha: .16),
                      borderRadius: context.corners(14),
                    ),
                    child: Icon(icon, color: hero.ink),
                  ),
                  const SizedBox(width: AppSpacing.md),
                  Expanded(
                    child: FitLongestWord(
                      child: Text(
                        title,
                        style: theme.textTheme.titleLarge?.copyWith(
                          color: hero.ink,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ),
                  ),
                  if (stat case final stat?)
                    Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 10,
                        vertical: 4,
                      ),
                      decoration: BoxDecoration(
                        color: hero.ink.withValues(alpha: .16),
                        borderRadius: context.corners(AppRadii.xl),
                      ),
                      child: Text(
                        stat,
                        style: theme.textTheme.labelLarge?.copyWith(
                          color: hero.ink,
                        ),
                      ),
                    ),
                ],
              ),
              const SizedBox(height: AppSpacing.sm),
              Text(
                subtitle,
                style: theme.textTheme.bodyMedium?.copyWith(
                  color: hero.ink.withValues(alpha: .9),
                  height: 1.6,
                ),
              ),
              ?footer,
            ],
          ),
        ),
      ),
    );
  }
}

/// One row of filter chips that scrolls sideways instead of wrapping.
class ChipStrip<T> extends StatelessWidget {
  const ChipStrip({
    required this.options,
    required this.selected,
    required this.onSelected,
    super.key,
  });

  /// Value and label of each chip, in order.
  final List<(T, String)> options;
  final T selected;
  final ValueChanged<T> onSelected;

  @override
  Widget build(BuildContext context) => SingleChildScrollView(
    scrollDirection: Axis.horizontal,
    padding: const EdgeInsets.symmetric(vertical: AppSpacing.xs),
    child: Row(
      children: [
        for (final (value, label) in options)
          Padding(
            padding: const EdgeInsetsDirectional.only(end: AppSpacing.sm),
            child: ChoiceChip(
              label: Text(label),
              selected: value == selected,
              showCheckmark: false,
              onSelected: (_) => onSelected(value),
            ),
          ),
      ],
    ),
  );
}

/// A small rounded label: a category, a reading time, an issue number.
class MetaPill extends StatelessWidget {
  const MetaPill({required this.label, this.icon, this.color, super.key});

  final String label;
  final IconData? icon;
  final Color? color;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final tint = color ?? theme.colorScheme.primary;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
      decoration: BoxDecoration(
        color: tint.withValues(alpha: .12),
        borderRadius: context.corners(AppRadii.xl),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (icon != null) ...[
            Icon(icon, size: 14, color: tint),
            const SizedBox(width: 4),
          ],
          Flexible(
            child: Text(
              label,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: theme.textTheme.labelMedium?.copyWith(color: tint),
            ),
          ),
        ],
      ),
    );
  }
}

/// A titled block of long text with an icon, used for the parts of an
/// issue or an article.
class ReadingSection extends StatelessWidget {
  const ReadingSection({
    required this.icon,
    required this.heading,
    required this.text,
    this.scale = 1,
    this.tinted = false,
    super.key,
  });

  final IconData icon;
  final String heading;
  final String text;
  final double scale;

  /// Shown on a tinted card, for summaries and conclusions.
  final bool tinted;

  @override
  Widget build(BuildContext context) {
    if (text.trim().isEmpty) return const SizedBox.shrink();
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final content = Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Icon(icon, size: 20, color: scheme.primary),
            const SizedBox(width: AppSpacing.sm),
            Expanded(
              child: Text(
                heading,
                style: theme.textTheme.titleMedium?.copyWith(
                  fontWeight: FontWeight.w700,
                ),
              ),
            ),
          ],
        ),
        const SizedBox(height: AppSpacing.sm),
        SelectableText(text, style: readingBodyStyle(context, scale: scale)),
      ],
    );
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.lg),
      child: tinted
          ? DecoratedBox(
              decoration: BoxDecoration(
                color: scheme.primaryContainer.withValues(alpha: .55),
                borderRadius: context.corners(AppRadii.lg),
                border: BorderDirectional(
                  start: BorderSide(color: scheme.primary, width: 4),
                ),
              ),
              child: Padding(
                padding: const EdgeInsets.all(AppSpacing.md),
                child: content,
              ),
            )
          : content,
    );
  }
}

/// Text size controls for a reading screen's app bar.
class TextSizeMenu extends StatelessWidget {
  const TextSizeMenu({
    required this.onSmaller,
    required this.onLarger,
    super.key,
  });

  final VoidCallback onSmaller;
  final VoidCallback onLarger;

  @override
  Widget build(BuildContext context) {
    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    return PopupMenuButton<bool>(
      tooltip: arabic ? 'حجم الخط' : 'Text size',
      icon: const Icon(Icons.text_fields),
      onSelected: (larger) => larger ? onLarger() : onSmaller(),
      itemBuilder: (_) => [
        PopupMenuItem(
          value: true,
          child: ListTile(
            contentPadding: EdgeInsets.zero,
            leading: const Icon(Icons.text_increase),
            title: Text(arabic ? 'تكبير الخط' : 'Larger text'),
          ),
        ),
        PopupMenuItem(
          value: false,
          child: ListTile(
            contentPadding: EdgeInsets.zero,
            leading: const Icon(Icons.text_decrease),
            title: Text(arabic ? 'تصغير الخط' : 'Smaller text'),
          ),
        ),
      ],
    );
  }
}

/// The actions at the foot of a reading card: the same small labelled
/// buttons on the dua and on the hadith of the day.
class CardActions extends StatelessWidget {
  const CardActions({required this.children, super.key});

  final List<Widget> children;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(top: AppSpacing.md),
    child: Wrap(
      spacing: AppSpacing.sm,
      runSpacing: AppSpacing.xs,
      children: children,
    ),
  );
}

class CardAction extends StatelessWidget {
  const CardAction({
    required this.icon,
    required this.label,
    required this.onPressed,
    this.selected = false,
    super.key,
  });

  final IconData icon;
  final String label;
  final VoidCallback? onPressed;
  final bool selected;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    return Semantics(
      selected: selected,
      child: FilledButton.tonalIcon(
        style: FilledButton.styleFrom(
          backgroundColor: selected
              ? scheme.primaryContainer
              : scheme.surfaceContainer,
          foregroundColor: selected
              ? scheme.onPrimaryContainer
              : scheme.onSurface,
          minimumSize: const Size(0, 40),
          padding: const EdgeInsets.symmetric(horizontal: AppSpacing.md),
          textStyle: Theme.of(context).textTheme.labelMedium,
        ),
        onPressed: onPressed,
        icon: Icon(icon, size: 18),
        label: Text(label),
      ),
    );
  }
}

/// A verse or a saying set apart from the words around it, with its place.
/// The journeys and the Academy lessons use the same one.
class QuoteCard extends StatelessWidget {
  const QuoteCard({
    required this.text,
    this.source,
    this.icon = Icons.menu_book_outlined,
    this.quranScript = false,
    super.key,
  });

  final String text;
  final String? source;
  final IconData icon;

  /// Set in the Mushaf's script; for Arabic verses.
  final bool quranScript;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
      child: DecoratedBox(
        decoration: BoxDecoration(
          color: scheme.surfaceContainerLow,
          borderRadius: context.corners(AppRadii.md),
          border: BorderDirectional(
            start: BorderSide(color: scheme.primary, width: 3),
          ),
        ),
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                text,
                style: theme.textTheme.bodyLarge?.copyWith(
                  height: quranScript ? 2.0 : 1.8,
                  fontSize: quranScript ? 20 : null,
                  fontFamily: quranScript ? AppTheme.quranFontFamily : null,
                ),
              ),
              if (source case final source?) ...[
                const SizedBox(height: AppSpacing.xs),
                Row(
                  children: [
                    Icon(icon, size: 16, color: scheme.onSurfaceVariant),
                    const SizedBox(width: AppSpacing.xs),
                    Expanded(
                      child: Text(
                        source,
                        style: theme.textTheme.labelMedium?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                      ),
                    ),
                  ],
                ),
              ],
            ],
          ),
        ),
      ),
    );
  }
}
