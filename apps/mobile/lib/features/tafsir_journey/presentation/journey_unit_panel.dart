import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../academy/domain/academy_activity_engine.dart';
import '../../academy/domain/academy_models.dart';
import '../../articles/data/article_catalog.dart';
import '../../fiqh/data/fiqh_catalog.dart';
import '../../journeys/presentation/journey_lesson_view.dart';
import '../../journeys/presentation/journey_sections.dart';
import '../../names/names_screen.dart';
import '../data/journey_offline.dart';
import '../data/journey_repository.dart';
import '../domain/journey_content.dart';
import 'journey_media_controls.dart';
import 'journey_unit_label.dart';

class JourneyUnitPanel extends ConsumerWidget {
  const JourneyUnitPanel({
    required this.query,
    required this.ayah,
    required this.completed,
    this.showTitle = true,
    this.onAnswer,
    this.onExplanation,
    super.key,
  });

  final JourneyQuery query;
  final String ayah;

  /// The unit counts as studied: it completes by itself once the learner
  /// reaches its last verse or answers every knowledge check.
  final bool completed;
  final bool showTitle;

  /// Called with a question id, whether the choice matched the source key,
  /// and how many questions the unit offers.
  final void Function(String id, bool correct, int count)? onAnswer;

  /// Called when the learner opens the lesson's explanation text.
  final VoidCallback? onExplanation;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final state = ref.watch(journeyContentProvider(query));
    String copy(String ar, String en) => journeyText(context, ar, en);
    final language = Localizations.localeOf(context).languageCode == 'ar'
        ? 'ar'
        : 'en';
    return state.when(
      loading: () => const Center(
        child: Padding(
          padding: EdgeInsets.all(AppSpacing.md),
          child: MadarLoader(size: 36),
        ),
      ),
      error: (_, _) => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            copy(
              'تعذّر تحميل مواد الوحدة. تحقق من الاتصال ثم أعد المحاولة.',
              'Could not load the unit’s materials. Check your connection and try again.',
            ),
          ),
          const SizedBox(height: AppSpacing.sm),
          Align(
            alignment: AlignmentDirectional.centerStart,
            child: FilledButton.tonalIcon(
              onPressed: () => ref.invalidate(journeyContentProvider(query)),
              icon: const Icon(Icons.refresh_rounded),
              label: Text(copy('أعد المحاولة', 'Try again')),
            ),
          ),
        ],
      ),
      data: (loaded) {
        if (loaded == null) {
          return Text(
            copy(
              'المواد التعليمية للوحدة قيد المراجعة.',
              'The unit’s learning materials are under review.',
            ),
          );
        }
        final unit = loaded.content;
        final lesson = unit.lessons[language]!;
        final paragraph = lesson.verses[ayah];
        final sections = unit.sectionsFor(language);
        final isDraft = unit.visibility == JourneyVisibility.privateStaging;
        // A finished lesson is read as one continuous chapter, drawn by the
        // same reader as a journey session. It stands in for the unit's
        // overview, verse explanation, lesson text and reflection, which it
        // already holds; the verses, the unit's place, its checks and the
        // learner's progress stay as they are.
        final document = unit.lessonDocument(language);
        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (isDraft)
              Text(
                copy('معاينة تحريرية خاصة', 'Private editorial preview'),
                style: Theme.of(context).textTheme.labelMedium,
              ),
            if (showTitle && document == null)
              Text(
                language == 'ar' ? unit.title.ar : unit.title.en,
                style: Theme.of(context).textTheme.titleLarge,
              ),
            // Optional lesson parts, shown only when the reviewed document
            // has them.
            if (document != null)
              // Showing the lesson records no step of its own: progress
              // still comes from reaching the last verse or the checks.
              JourneyLessonView(
                key: const ValueKey('journey-unit-lesson'),
                lesson: document,
                language: unit.lessonLanguage(language),
                placement: journeyJoin(context, [
                  copy('ختمة التفسير', 'Tafsir journey'),
                  journeyUnitNumber(context, query.order),
                ]),
              ),
            if (document == null)
              if (sections.overview case final overview?)
                JourneySection(
                  key: const ValueKey('journey-overview'),
                  title: copy('المعنى الإجمالي', 'Overview'),
                  icon: Icons.lightbulb_outline_rounded,
                  child: JourneyProse(overview),
                ),
            if (document == null && paragraph != null)
              Padding(
                padding: const EdgeInsets.only(bottom: AppSpacing.sm),
                child: MadarCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Row(
                        children: [
                          const MadarRowIcon(
                            Icons.menu_book_rounded,
                            category: MadarCategory.quran,
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Text(
                              copy('شرح الآية', 'Verse explanation'),
                              style: const TextStyle(
                                fontSize: 15,
                                fontWeight: FontWeight.w600,
                              ),
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: AppSpacing.sm),
                      SelectableText(
                        paragraph,
                        key: const ValueKey('journey-verse-explanation'),
                        style: Theme.of(context).textTheme.bodyLarge
                            ?.copyWith(height: 1.7),
                      ),
                    ],
                  ),
                ),
              ),
            if (sections.vocabulary.isNotEmpty)
              JourneySection(
                key: const ValueKey('journey-vocabulary'),
                title: copy('المفردات', 'Vocabulary'),
                icon: Icons.translate_rounded,
                initiallyExpanded: false,
                child: JourneyVocabularyList(
                  items: [
                    // This verse's words first, then the rest of the unit.
                    for (final word in sections.vocabulary)
                      if (word.verse == ayah)
                        (term: word.term, meaning: word.meaning),
                    for (final word in sections.vocabulary)
                      if (word.verse != ayah)
                        (term: word.term, meaning: word.meaning),
                  ],
                ),
              ),
            if (document == null)
              JourneySection(
                title: copy('نص الدرس', 'Lesson text'),
                icon: Icons.article_outlined,
                initiallyExpanded: false,
                onOpen: onExplanation,
                child: SelectableText(lesson.text),
              ),
            if (document == null)
              if (sections.reflection case final reflection?)
                JourneySection(
                  key: const ValueKey('journey-reflection'),
                  title: copy('وقفة تأمل', 'Reflection'),
                  icon: Icons.self_improvement_rounded,
                  initiallyExpanded: false,
                  child: JourneyProse(reflection),
                ),
            if (unit.related.isNotEmpty)
              _JourneyRelated(related: unit.related, draft: isDraft),
            if (unit.activity.isNotEmpty)
              JourneySection(
                title: copy('نشاط اختياري', 'Optional activity'),
                icon: Icons.edit_note_rounded,
                initiallyExpanded: false,
                child: SelectableText(unit.activity),
              ),
            if (unit.questionCount > 0)
              JourneySection(
                title: copy('أسئلة الفهم', 'Knowledge checks'),
                icon: Icons.quiz_outlined,
                initiallyExpanded: false,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    if (unit.questions.length < unit.questionCount)
                      Text(
                        copy(
                          'بعض الأسئلة بانتظار تحقق الصيغة.',
                          'Some questions await formatting review.',
                        ),
                      ),
                    for (final question in unit.questions)
                      _QuestionCard(
                        key: ValueKey((unit.id, question.id, unit.revision)),
                        question: question,
                        onAnswer: onAnswer == null
                            ? null
                            : (correct) => onAnswer!(
                                question.id,
                                correct,
                                unit.questions.length,
                              ),
                      ),
                  ],
                ),
              ),
            for (final media in unit.media.where(
              (item) => item.language == language,
            ))
              JourneyMediaControls(key: ValueKey(media.digest), media: media),
            if (!isDraft && completed)
              Row(
                children: [
                  Icon(
                    Icons.check_circle_rounded,
                    size: 18,
                    color: Theme.of(context).colorScheme.primary,
                  ),
                  const SizedBox(width: 6),
                  Text(copy('تمت الدراسة', 'Studied')),
                ],
              ),
            if (loaded.offline) Text(copy('نسخة دون اتصال', 'Offline copy')),
            if (unit.canDownload && ref.watch(journeyOfflineProvider).available)
              _UnitDownload(
                query: query,
                saved: loaded.saved,
                json: loaded.json,
              ),
          ],
        );
      },
    );
  }
}

class _UnitDownload extends ConsumerStatefulWidget {
  const _UnitDownload({
    required this.query,
    required this.saved,
    required this.json,
  });
  final JourneyQuery query;
  final bool saved;
  final String json;

  @override
  ConsumerState<_UnitDownload> createState() => _UnitDownloadState();
}

class _UnitDownloadState extends ConsumerState<_UnitDownload> {
  bool _busy = false;

  Future<void> _toggle() async {
    setState(() => _busy = true);
    final store = ref.read(journeyOfflineProvider);
    try {
      if (widget.saved) {
        await store.remove(widget.query.order);
      } else {
        await store.save(widget.query.order, widget.json);
      }
      if (mounted) ref.invalidate(journeyContentProvider(widget.query));
    } on Exception {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              journeyText(
                context,
                'تعذّر تحديث التنزيل.',
                'Could not update the download.',
              ),
            ),
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => TextButton.icon(
    onPressed: _busy ? null : _toggle,
    icon: Icon(widget.saved ? Icons.delete_outline : Icons.download_outlined),
    label: Text(
      widget.saved
          ? journeyText(context, 'إزالة نسخة الوحدة', 'Remove offline unit')
          : journeyText(context, 'تنزيل نص الوحدة', 'Download unit text'),
    ),
  );
}

class _JourneyRelated extends ConsumerStatefulWidget {
  const _JourneyRelated({required this.related, required this.draft});

  final List<JourneyRelated> related;
  final bool draft;

  @override
  ConsumerState<_JourneyRelated> createState() => _JourneyRelatedState();
}

class _JourneyRelatedState extends ConsumerState<_JourneyRelated> {
  bool _open = false;

  @override
  Widget build(BuildContext context) {
    String copy(String ar, String en) => journeyText(context, ar, en);
    return JourneySection(
      title: copy('مواد مرتبطة', 'Related materials'),
      icon: Icons.link_rounded,
      initiallyExpanded: false,
      onOpen: () => setState(() => _open = true),
      child: _open ? _publishedResources(context) : const SizedBox.shrink(),
    );
  }

  (String, String) _nameText(DivineName? name, bool ar) => name == null
      ? ('', '')
      : (
          ar ? name.display : name.transliteration,
          ar ? name.description.ar : name.description.en,
        );

  Widget _publishedResources(BuildContext context) {
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final language = ar ? 'ar' : 'en';
    final types = {
      for (final link in widget.related)
        if (!link.previewText.containsKey(language)) link.type,
    };
    final articles = types.contains('article')
        ? ref.watch(articleCatalogProvider)
        : null;
    final fiqh = types.contains('fiqh_issue')
        ? ref.watch(fiqhCatalogProvider)
        : null;
    final names = types.contains('name_of_allah')
        ? ref.watch(divineNamesProvider)
        : null;
    final articleIndex = {
      for (final row
          in articles?.asData?.value?.articles ?? const <ArticleRecord>[])
        if (row['status'] == 'published') row['id']: row,
    };
    final fiqhIndex = {
      for (final row in fiqh?.asData?.value?.issues ?? const <FiqhRecord>[])
        if (row['status'] == 'published') row['id']: row,
    };
    final nameIndex = {
      for (final name in names?.asData?.value ?? const <DivineName>[])
        name.id: name,
    };
    final cards = <Widget>[];
    for (final candidate in widget.related) {
      final preview = candidate.previewText[language];
      final (title, body) = preview != null
          ? (preview.title, preview.body)
          : switch (candidate.type) {
              'article' => (
                articleText(articleIndex[candidate.id]?['title'], ar),
                articleText(articleIndex[candidate.id]?['body'], ar),
              ),
              'fiqh_issue' => (
                fiqhText(fiqhIndex[candidate.id]?['title'], ar),
                fiqhText(fiqhIndex[candidate.id]?['summary'], ar),
              ),
              'name_of_allah' => _nameText(nameIndex[candidate.id], ar),
              _ => ('', ''),
            };
      if (title.isEmpty || body.isEmpty) continue;
      cards.add(
        ExpansionTile(
          title: Text(title),
          subtitle: candidate.scope.isEmpty
              ? null
              : Text(candidate.scope, textDirection: TextDirection.ltr),
          children: [
            Padding(
              padding: const EdgeInsets.all(AppSpacing.md),
              child: SelectableText(body),
            ),
          ],
        ),
      );
    }
    final loading =
        articles?.isLoading == true ||
        fiqh?.isLoading == true ||
        names?.isLoading == true;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (widget.draft)
          Text(
            journeyText(
              context,
              'علاقات مقترحة قيد المراجعة.',
              'Proposed relationships under review.',
            ),
          ),
        if (loading && cards.isEmpty)
          const Center(child: CircularProgressIndicator()),
        ...cards,
        if (!loading && cards.isEmpty)
          Text(
            journeyText(
              context,
              'لا تتوفر مواد منشورة لهذه اللغة.',
              'No published materials available in this language.',
            ),
          ),
      ],
    );
  }
}

class _QuestionCard extends StatefulWidget {
  const _QuestionCard({required this.question, this.onAnswer, super.key});
  final JourneyQuestion question;
  final ValueChanged<bool>? onAnswer;

  @override
  State<_QuestionCard> createState() => _QuestionCardState();
}

class _QuestionCardState extends State<_QuestionCard> {
  String? _picked;

  @override
  Widget build(BuildContext context) {
    final question = widget.question;
    final activity = AcademyActivity.parse({
      'id': question.id,
      'revision': 1,
      'type': 'scenario',
      'trackCompletion': false,
      'items': [
        {
          'id': question.id,
          'text': {'ar': question.prompt, 'en': question.prompt},
          'options': [
            for (final option in question.options)
              {
                'id': option.id,
                'text': {'ar': option.text, 'en': option.text},
              },
          ],
        },
      ],
      'key': {
        question.id: [question.answer],
      },
    })!;
    final selected = _picked;
    final correct = selected == null
        ? null
        : academyActivityCheck(activity, {question.id: selected}).correct == 1;
    final scheme = Theme.of(context).colorScheme;
    final tint = MadarCategory.quran.colors(Theme.of(context).brightness);
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SelectableText(
            question.prompt,
            style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700),
          ),
          const SizedBox(height: AppSpacing.sm),
          for (final option in question.options)
            Padding(
              padding: const EdgeInsets.only(bottom: 8),
              child: Semantics(
                button: true,
                selected: selected == option.id,
                child: MadarCard(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 14,
                    vertical: 12,
                  ),
                  color: selected == option.id ? tint.background : null,
                  borderColor: selected == option.id ? tint.foreground : null,
                  onTap: () {
                    final chosen = selected != option.id;
                    setState(() => _picked = chosen ? option.id : null);
                    if (chosen) {
                      widget.onAnswer?.call(
                        academyActivityCheck(activity, {
                              question.id: option.id,
                            }).correct ==
                            1,
                      );
                    }
                  },
                  child: Text('${option.id}. ${option.text}'),
                ),
              ),
            ),
          if (correct != null)
            MadarCard(
              color: correct ? tint.background : scheme.surfaceContainer,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text(
                    correct
                        ? journeyText(context, 'إجابة صحيحة', 'Correct')
                        : journeyText(
                            context,
                            'راجع الإجابة من المصدر',
                            'Review the source answer',
                          ),
                    style: const TextStyle(
                      fontSize: 15,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                  const SizedBox(height: 4),
                  SelectableText(question.answerSource),
                ],
              ),
            ),
        ],
      ),
    );
  }
}
