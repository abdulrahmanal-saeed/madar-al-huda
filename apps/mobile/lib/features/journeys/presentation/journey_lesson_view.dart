import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../quran/data/mushaf_edition.dart';
import '../domain/lesson_markup.dart';
import 'story_parts.dart';

/// One finished lesson drawn as a chapter: its title, then its sections in
/// order with verses and hadith set inside the text, a practical step and a
/// summary set apart, and its notes and sources at the end. Footnote
/// numbers jump to their note and back. Nothing here leads away from the
/// lesson: related material is shown by the session page, after it.
class JourneyLessonView extends StatefulWidget {
  const JourneyLessonView({
    required this.lesson,
    required this.language,
    this.placement,
    this.picture,
    super.key,
  });

  final LessonDocument lesson;

  /// A quiet line under the title naming where the lesson sits, such as
  /// the journey and the session number. The page around the lesson does
  /// not repeat the title.
  final String? placement;

  /// Where a story's picture is loaded from, by its file name.
  final Uri? Function(String file)? picture;

  /// The language the lesson is written in, which sets its direction even
  /// when the app is in the other one (an Arabic lesson shown as the
  /// stand-in for a missing English one).
  final String language;

  @override
  State<JourneyLessonView> createState() => _JourneyLessonViewState();
}

class _JourneyLessonViewState extends State<JourneyLessonView> {
  final _noteKeys = <int, GlobalKey>{};
  final _refKeys = <int, GlobalKey>{};

  GlobalKey _noteKey(int n) =>
      _noteKeys.putIfAbsent(n, () => GlobalKey(debugLabel: 'lesson-note-$n'));

  GlobalKey? _refKey(int n) {
    if (_refKeys.containsKey(n)) return null;
    return _refKeys[n] = GlobalKey(debugLabel: 'lesson-ref-$n');
  }

  final _used = <String, int>{};

  /// A lesson may quote one hadith twice, or have two practical steps: the
  /// first keeps the plain key, each later one gets its own.
  ValueKey<String> _once(String name) {
    final times = _used.update(name, (n) => n + 1, ifAbsent: () => 1);
    return ValueKey(times == 1 ? name : '$name-$times');
  }

  void _jump(GlobalKey? key) {
    final target = key?.currentContext;
    if (target == null) return;
    Scrollable.ensureVisible(
      target,
      alignment: 0.2,
      duration: const Duration(milliseconds: 300),
      curve: Curves.easeInOut,
    );
  }

  @override
  Widget build(BuildContext context) {
    // Marker keys are handed out while building, first use of a number
    // first, so the "back" link returns to where the reader came from.
    _refKeys.clear();
    _used.clear();
    final lesson = widget.lesson;
    final ar = widget.language == 'ar';
    final theme = Theme.of(context);
    final direction = ar ? TextDirection.rtl : TextDirection.ltr;
    final minutes = lesson.readingMinutes(widget.language);
    // The lesson's own words follow the lesson's language, even when it
    // stands in for the other one.
    final words = _words(widget.language);
    return Directionality(
      textDirection: direction,
      child: Column(
        key: const ValueKey('journey-lesson'),
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            lesson.title,
            key: const ValueKey('journey-lesson-title'),
            style: theme.textTheme.titleLarge?.copyWith(
              fontWeight: FontWeight.w800,
            ),
          ),
          if (widget.placement case final where?) ...[
            const SizedBox(height: AppSpacing.xs),
            Text(
              where,
              key: const ValueKey('journey-lesson-context'),
              style: theme.textTheme.labelLarge?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
              ),
            ),
          ],
          if (lesson.subtitle case final subtitle?) ...[
            const SizedBox(height: AppSpacing.xs),
            Text(
              subtitle,
              style: theme.textTheme.bodyMedium?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
              ),
            ),
          ],
          const SizedBox(height: AppSpacing.xs),
          Text(
            words.lessonReadingTime(
              minutes,
              localizedDigits('$minutes', widget.language),
            ),
            key: const ValueKey('journey-lesson-minutes'),
            style: theme.textTheme.labelMedium?.copyWith(
              color: theme.colorScheme.onSurfaceVariant,
            ),
          ),
          const SizedBox(height: AppSpacing.md),
          ..._blocks(context, theme),
          const SizedBox(height: AppSpacing.lg),
          if (lesson.story)
            StorySources(
              title: words.storySources,
              notes: [
                for (final note in lesson.footnotes)
                  TextSpan(children: _spans(theme, note.parts)),
              ],
            )
          else ...[
            const Divider(),
            Text(
              words.lessonNotesAndSources,
              key: const ValueKey('journey-lesson-notes'),
              style: theme.textTheme.titleMedium?.copyWith(
                fontWeight: FontWeight.w700,
              ),
            ),
            const SizedBox(height: AppSpacing.sm),
            for (final note in lesson.footnotes) _note(context, theme, note),
          ],
        ],
      ),
    );
  }

  List<Widget> _blocks(BuildContext context, ThemeData theme) {
    final out = <Widget>[];
    final blocks = widget.lesson.blocks;
    for (var i = 0; i < blocks.length; i++) {
      final block = blocks[i];
      if (block is LessonHeading && block.section != LessonSection.body) {
        // A practical step or the summary, with the blocks under it, in
        // one panel of its own.
        final inner = <LessonBlock>[];
        while (i + 1 < blocks.length &&
            blocks[i + 1] is! LessonHeading &&
            blocks[i + 1].section == block.section) {
          inner.add(blocks[++i]);
        }
        out.add(_panel(context, theme, block, inner));
        continue;
      }
      out.add(_block(context, theme, block));
    }
    return out;
  }

  Widget _panel(
    BuildContext context,
    ThemeData theme,
    LessonHeading heading,
    List<LessonBlock> inner,
  ) {
    final practice = heading.section == LessonSection.practice;
    final scheme = theme.colorScheme;
    return Padding(
      padding: const EdgeInsets.only(top: AppSpacing.md),
      child: DecoratedBox(
        key: _once(
          practice ? 'journey-lesson-practice' : 'journey-lesson-summary',
        ),
        decoration: BoxDecoration(
          color: practice
              ? scheme.secondaryContainer.withValues(alpha: 0.5)
              : scheme.surfaceContainerHigh,
          borderRadius: context.corners(AppRadii.md),
        ),
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                children: [
                  Icon(
                    practice
                        ? Icons.directions_walk_rounded
                        : Icons.summarize_outlined,
                    size: 20,
                    color: scheme.primary,
                  ),
                  const SizedBox(width: AppSpacing.sm),
                  Expanded(
                    child: Semantics(
                      header: true,
                      child: Text(
                        heading.text,
                        style: theme.textTheme.titleMedium?.copyWith(
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ),
                  ),
                ],
              ),
              for (final block in inner) _block(context, theme, block),
            ],
          ),
        ),
      ),
    );
  }

  Widget _block(BuildContext context, ThemeData theme, LessonBlock block) {
    // A story is read aloud with a child beside the reader: larger words.
    final body = theme.textTheme.bodyLarge?.copyWith(
      height: 1.8,
      fontSize: widget.lesson.story ? 19 : null,
    );
    return switch (block) {
      LessonHeading(:final text) => Padding(
        padding: const EdgeInsets.only(
          top: AppSpacing.lg,
          bottom: AppSpacing.xs,
        ),
        child: Semantics(
          header: true,
          child: Text(
            text,
            style: theme.textTheme.titleMedium?.copyWith(
              fontWeight: FontWeight.w800,
            ),
          ),
        ),
      ),
      LessonParagraph(:final parts) => Padding(
        padding: const EdgeInsets.only(top: AppSpacing.sm),
        child: Text.rich(TextSpan(children: _spans(theme, parts)), style: body),
      ),
      LessonList(:final items) => Padding(
        padding: const EdgeInsets.only(top: AppSpacing.sm),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            for (final item in items)
              Padding(
                padding: const EdgeInsets.only(bottom: AppSpacing.xs),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('•  ', style: body),
                    Expanded(
                      child: Text.rich(
                        TextSpan(children: _spans(theme, item)),
                        style: body,
                      ),
                    ),
                  ],
                ),
              ),
          ],
        ),
      ),
      LessonPicture(:final file, :final description) => StoryPicture(
        url: widget.picture?.call(file),
        description: description,
      ),
      LessonQuestion() => StoryQuestion(
        key: ValueKey('story-question-${block.text}'),
        question: block,
        tryAgain: _words(widget.language).storyTryAgain,
      ),
      LessonQuran() => _QuranQuote(block: block, language: widget.language),
      LessonHadith(:final label, :final text) => _Quote(
        key: _once('journey-lesson-hadith-${block.reference}'),
        icon: Icons.format_quote_rounded,
        text: _quoted(text, widget.language),
        // An Arabic lesson shows its numbers in Arabic-Indic digits, also
        // in a source label written with Latin ones.
        source: localizedDigits(label, widget.language),
        arabicScript: widget.language == 'ar',
      ),
    };
  }

  List<InlineSpan> _spans(ThemeData theme, List<LessonInline> parts) => [
    for (final part in parts)
      // A story's sources are folded at its end, for the parents; no small
      // numbers stand between the child and the words.
      if (!(widget.lesson.story && part is LessonNoteRef))
        switch (part) {
          LessonText(:final text, :final bold) => TextSpan(
            text: text,
            style: bold ? const TextStyle(fontWeight: FontWeight.w700) : null,
          ),
          LessonNoteRef(:final number) => WidgetSpan(
            alignment: PlaceholderAlignment.top,
            child: _NoteMarker(
              key: _refKey(number),
              number: number,
              language: widget.language,
              onTap: () => _jump(_noteKeys[number] ?? _noteKey(number)),
            ),
          ),
        },
  ];

  Widget _note(BuildContext context, ThemeData theme, LessonFootnote note) {
    final ar = widget.language == 'ar';
    return Padding(
      key: _noteKey(note.number),
      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            '${ar ? localizedDigits('${note.number}', 'ar') : note.number}. ',
            style: theme.textTheme.bodySmall?.copyWith(
              fontWeight: FontWeight.w700,
            ),
          ),
          Expanded(
            child: Text.rich(
              TextSpan(children: _spans(theme, note.parts)),
              style: theme.textTheme.bodySmall?.copyWith(height: 1.6),
            ),
          ),
          IconButton(
            key: ValueKey('journey-lesson-back-${note.number}'),
            visualDensity: VisualDensity.compact,
            tooltip: _words(widget.language).lessonBackToText,
            icon: const Icon(Icons.keyboard_return_rounded, size: 18),
            onPressed: () => _jump(_refKeys[note.number]),
          ),
        ],
      ),
    );
  }
}

class _NoteMarker extends StatelessWidget {
  const _NoteMarker({
    required this.number,
    required this.language,
    required this.onTap,
    super.key,
  });

  final int number;
  final String language;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final label = _words(language)
        .lessonNoteLabel(localizedDigits('$number', language));
    return Semantics(
      button: true,
      label: label,
      excludeSemantics: true,
      child: InkWell(
        key: ValueKey('journey-lesson-marker-$number'),
        onTap: onTap,
        borderRadius: AppRadii.smAll,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 2),
          child: Text(
            language == 'ar' ? localizedDigits('$number', 'ar') : '$number',
            style: theme.textTheme.labelSmall?.copyWith(
              color: theme.colorScheme.primary,
              fontWeight: FontWeight.w700,
            ),
          ),
        ),
      ),
    );
  }
}

/// A verse set inside the lesson, with its place in the Qur'an. The words
/// are the ones the lesson carries; the reader opens the mushaf from the
/// related material after the lesson, not from here.
class _QuranQuote extends ConsumerWidget {
  const _QuranQuote({required this.block, required this.language});

  final LessonQuran block;
  final String language;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final edition = ref.watch(mushafEditionProvider).value;
    final name = (edition != null && block.surah <= edition.surahs.length)
        ? edition.surahs[block.surah - 1].name(language)
        : null;
    final ar = language == 'ar';
    final where = ar
        ? '[${name ?? localizedDigits('${block.surah}', 'ar')}: ${localizedDigits('${block.ayah}', 'ar')}]'
        : '${name ?? _words(language).lessonQuranFallback} '
              '${block.surah}:${block.ayah}';
    return _Quote(
      key: ValueKey('journey-lesson-quran-${block.surah}:${block.ayah}'),
      icon: Icons.menu_book_outlined,
      text: ar ? '﴿${block.text}﴾' : '“${block.text}”',
      source: where,
      arabicScript: ar,
      quran: true,
    );
  }
}

class _Quote extends StatelessWidget {
  const _Quote({
    required this.icon,
    required this.text,
    required this.source,
    required this.arabicScript,
    this.quran = false,
    super.key,
  });

  final IconData icon;
  final String text;
  final String source;
  final bool arabicScript;
  final bool quran;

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
                  height: quran && arabicScript ? 2.0 : 1.8,
                  fontSize: quran && arabicScript ? 20 : null,
                  fontFamily: quran && arabicScript
                      ? AppTheme.quranFontFamily
                      : null,
                ),
              ),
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
          ),
        ),
      ),
    );
  }
}

/// The heading over the related material a session points to, shown only
/// after a lesson and marked optional.
class JourneyLessonRelatedHeading extends StatelessWidget {
  const JourneyLessonRelatedHeading({super.key});

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      key: const ValueKey('journey-lesson-related'),
      padding: const EdgeInsets.only(top: AppSpacing.xl, bottom: AppSpacing.sm),
      child: Text(
        context.l10n.lessonRelatedHeading,
        style: theme.textTheme.titleMedium?.copyWith(
          fontWeight: FontWeight.w700,
        ),
      ),
    );
  }
}

/// The app's strings in the lesson's own language.
AppLocalizations _words(String language) =>
    lookupAppLocalizations(Locale(language == 'ar' ? 'ar' : 'en'));

/// Quotation marks around a hadith, unless the lesson already put its own,
/// so a quote is never wrapped twice.
String _quoted(String text, String language) {
  const marks = '"“”«»\'';
  final t = text.trim();
  if (t.length > 1 && marks.contains(t[0]) && marks.contains(t[t.length - 1])) {
    return language == 'ar'
        ? '«${t.substring(1, t.length - 1)}»'
        : '“${t.substring(1, t.length - 1)}”';
  }
  return language == 'ar' ? '«$t»' : '“$t”';
}
