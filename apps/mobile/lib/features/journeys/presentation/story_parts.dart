import 'dart:io';

import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../domain/lesson_markup.dart';

/// One picture of a story. Its place is kept while it loads, so the words
/// under it do not jump, and what it shows is written there when it cannot
/// be loaded (no connection).
class StoryPicture extends StatelessWidget {
  const StoryPicture({required this.url, required this.description, super.key});

  final Uri? url;
  final String description;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final instead = Center(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(Icons.image_outlined, color: scheme.onSurfaceVariant),
            const SizedBox(height: AppSpacing.sm),
            Flexible(
              child: Text(
                description,
                textAlign: TextAlign.center,
                overflow: TextOverflow.fade,
                style: Theme.of(context).textTheme.bodyMedium
                    ?.copyWith(color: scheme.onSurfaceVariant),
              ),
            ),
          ],
        ),
      ),
    );
    return Padding(
      padding: const EdgeInsets.only(top: AppSpacing.xl, bottom: AppSpacing.xs),
      child: Semantics(
        image: true,
        label: description,
        excludeSemantics: true,
        child: ClipRRect(
          borderRadius: context.corners(AppRadii.xl),
          child: AspectRatio(
            aspectRatio: 16 / 9,
            child: ColoredBox(
              color: scheme.surfaceContainerHigh,
              child: switch (url) {
                null => instead,
                // A downloaded story reads its picture from the phone.
                final url when url.isScheme('file') => Image.file(
                  File.fromUri(url),
                  fit: BoxFit.cover,
                  errorBuilder: (_, _, _) => instead,
                ),
                final url => Image.network(
                  url.toString(),
                  fit: BoxFit.cover,
                  errorBuilder: (_, _, _) => instead,
                ),
              },
            ),
          ),
        ),
      ),
    );
  }
}

/// A small question about the story. A wrong answer invites another try and
/// nothing is counted or kept.
class StoryQuestion extends StatefulWidget {
  const StoryQuestion({
    required this.question,
    required this.tryAgain,
    super.key,
  });

  final LessonQuestion question;
  final String tryAgain;

  @override
  State<StoryQuestion> createState() => _StoryQuestionState();
}

class _StoryQuestionState extends State<StoryQuestion> {
  int? _chosen;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final question = widget.question;
    final right = _chosen == question.right;
    return Padding(
      padding: const EdgeInsets.only(top: AppSpacing.xl),
      child: DecoratedBox(
        decoration: BoxDecoration(
          color: scheme.surfaceContainerHigh,
          borderRadius: context.corners(AppRadii.lg),
        ),
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.lg),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Semantics(
                header: true,
                child: Text(
                  question.text,
                  style: theme.textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w800,
                    height: 1.6,
                  ),
                ),
              ),
              const SizedBox(height: AppSpacing.sm),
              for (final (i, answer) in question.answers.indexed)
                Padding(
                  padding: const EdgeInsets.only(top: AppSpacing.sm),
                  child: _answer(theme, i, answer),
                ),
              if (_chosen != null)
                Padding(
                  padding: const EdgeInsets.only(top: AppSpacing.md),
                  child: Semantics(
                    liveRegion: true,
                    child: Text(
                      right ? question.praise : widget.tryAgain,
                      key: const ValueKey('story-question-reply'),
                      style: theme.textTheme.bodyLarge?.copyWith(
                        fontWeight: FontWeight.w700,
                        height: 1.6,
                      ),
                    ),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _answer(ThemeData theme, int i, String answer) {
    final scheme = theme.colorScheme;
    final chosen = _chosen == i;
    final right = chosen && i == widget.question.right;
    return Semantics(
      selected: chosen,
      child: OutlinedButton(
        key: ValueKey('story-answer-$i'),
        style: OutlinedButton.styleFrom(
          minimumSize: const Size.fromHeight(52),
          padding: const EdgeInsets.symmetric(
            horizontal: AppSpacing.lg,
            vertical: AppSpacing.md,
          ),
          foregroundColor: right
              ? scheme.onPrimary
              : chosen
              ? scheme.onSurfaceVariant
              : scheme.onSurface,
          backgroundColor: right ? scheme.primary : scheme.surface,
          side: BorderSide(
            color: right ? scheme.primary : scheme.outlineVariant,
          ),
        ),
        onPressed: () => setState(() => _chosen = i),
        child: Row(
          children: [
            Expanded(child: Text(answer, style: const TextStyle(fontSize: 17))),
            if (chosen)
              Icon(right ? Icons.check_rounded : Icons.refresh_rounded),
          ],
        ),
      ),
    );
  }
}

/// Where the story comes from, for the parents, closed until asked for.
class StorySources extends StatelessWidget {
  const StorySources({required this.title, required this.notes, super.key});

  final String title;
  final List<InlineSpan> notes;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return ExpansionTile(
      key: const ValueKey('story-sources'),
      tilePadding: EdgeInsets.zero,
      childrenPadding: const EdgeInsets.only(bottom: AppSpacing.md),
      shape: const Border(),
      title: Text(
        title,
        style: theme.textTheme.titleSmall?.copyWith(
          fontWeight: FontWeight.w700,
        ),
      ),
      children: [
        for (final note in notes)
          Padding(
            padding: const EdgeInsets.only(bottom: AppSpacing.sm),
            child: Align(
              alignment: AlignmentDirectional.centerStart,
              child: Text.rich(
                note,
                style: theme.textTheme.bodyMedium?.copyWith(height: 1.6),
              ),
            ),
          ),
      ],
    );
  }
}
