import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/reading_design.dart';
import '../domain/academy_blocks.dart';

/// The text of a lesson, block by block, exactly as published.
class AcademyBlocksView extends StatelessWidget {
  const AcademyBlocksView(this.blocks, {super.key});
  final List<AcademyBlock> blocks;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      for (final block in blocks)
        Padding(
          padding: const EdgeInsets.only(bottom: AppSpacing.md),
          child: _block(context, block),
        ),
    ],
  );

  /// The verses and sayings a paragraph quotes stand in their own cards.
  Widget _paragraph(String text, TextStyle? body) {
    final parts = splitQuotations(text);
    if (parts.length == 1 && !parts.single.quotation) {
      return Text(text, style: body);
    }
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final part in parts)
          if (part.quotation)
            QuoteCard(
              text: part.text,
              source: part.source,
              icon: part.quran
                  ? Icons.menu_book_outlined
                  : Icons.format_quote_rounded,
              quranScript: part.quran,
            )
          else
            Text(part.text, style: body),
      ],
    );
  }

  Widget _block(BuildContext context, AcademyBlock block) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final body = theme.textTheme.bodyLarge?.copyWith(height: 1.9);
    return switch (block.kind) {
      AcademyBlockKind.heading => Padding(
        padding: const EdgeInsets.only(top: AppSpacing.md),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Container(
              width: 4,
              height: 28,
              margin: const EdgeInsetsDirectional.only(end: AppSpacing.md),
              decoration: BoxDecoration(
                color: scheme.primary,
                borderRadius: BorderRadius.circular(99),
              ),
            ),
            Expanded(
              child: Text(
                block.text,
                style: block.level <= 1
                    ? theme.textTheme.headlineSmall
                    : theme.textTheme.titleLarge,
              ),
            ),
          ],
        ),
      ),
      AcademyBlockKind.paragraph => _paragraph(block.text, body),
      AcademyBlockKind.table => SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        child: Text(block.text, style: theme.textTheme.bodyMedium),
      ),
      AcademyBlockKind.quote => Container(
        padding: const EdgeInsetsDirectional.only(start: AppSpacing.lg),
        decoration: BoxDecoration(
          border: BorderDirectional(
            start: BorderSide(color: scheme.outlineVariant, width: 3),
          ),
        ),
        child: Text(block.text, style: body),
      ),
      AcademyBlockKind.listItem => Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          ExcludeSemantics(child: Text('•  ', style: body)),
          Expanded(child: Text(block.text, style: body)),
        ],
      ),
      AcademyBlockKind.note => Container(
        padding: const EdgeInsets.all(AppSpacing.md),
        decoration: BoxDecoration(
          color: scheme.surfaceContainerHighest.withValues(alpha: .5),
          borderRadius: context.corners(AppRadii.md),
        ),
        child: Text(block.text, style: theme.textTheme.bodyMedium),
      ),
    };
  }
}
