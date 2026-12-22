import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/domain/lesson_markup.dart';
import 'package:madar_al_huda/features/journeys/presentation/journey_lesson_view.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'journey_plan_screen_test.dart' show sequential;

/// The `lesson` document: one finished lesson in `madar.lesson/1` markup.
/// Every word here is an invented placeholder; there is no religious text.
String lessonMarkup({
  String title = 'Placeholder lesson',
  String language = 'en',
  int paragraphs = 1,
}) {
  final practice = language == 'ar'
      ? 'تطبيق عملي اختياري'
      : 'Optional practical step';
  final summary = language == 'ar' ? 'خلاصة الدرس' : 'Summary';
  return [
    '@title $title',
    '@subtitle Placeholder subtitle',
    '',
    'Opening placeholder paragraph with a note[^1].',
    '',
    '## First placeholder section',
    '',
    '::quran 1:1',
    'Placeholder verse words',
    '',
    for (var i = 0; i < paragraphs; i++)
      'Placeholder paragraph $i with **bold words** inside it.',
    '',
    '::hadith test:1 | Placeholder collection 1',
    'Placeholder hadith words',
    '',
    'A second paragraph that points to another note[^2].',
    '',
    '## $practice',
    '',
    '- First placeholder step.',
    '- Second placeholder step.',
    '',
    '## $summary',
    '',
    '- One placeholder point.',
    '',
    '[^1]: Placeholder source one.',
    '[^2]: Placeholder source two.',
  ].join('\n');
}

JourneySessionContent lessonWords(
  String journey,
  String session, {
  String? ar,
  String? en,
}) => JourneySessionContent(
  journeyId: journey,
  sessionId: session,
  documents: [
    (kind: 'overview', language: 'ar', text: 'نص اختبار للجلسة'),
    (kind: 'overview', language: 'en', text: 'Placeholder overview'),
    if (ar != null) (kind: 'lesson', language: 'ar', text: ar),
    if (en != null) (kind: 'lesson', language: 'en', text: en),
  ],
);

void main() {
  group('lesson markup', () {
    test('parses titles, sections, verses, hadith, lists and notes', () {
      final lesson = LessonDocument.parse(lessonMarkup())!;
      expect(lesson.title, 'Placeholder lesson');
      expect(lesson.subtitle, 'Placeholder subtitle');
      expect(lesson.footnotes.map((n) => n.number), [1, 2]);
      final quran = lesson.blocks.whereType<LessonQuran>().single;
      expect(
        (quran.surah, quran.ayah, quran.text),
        (1, 1, 'Placeholder verse words'),
      );
      final hadith = lesson.blocks.whereType<LessonHadith>().single;
      expect(hadith.reference, 'test:1');
      expect(hadith.label, 'Placeholder collection 1');
      final headings = lesson.blocks.whereType<LessonHeading>().toList();
      expect(headings.map((h) => h.section), [
        LessonSection.body,
        LessonSection.practice,
        LessonSection.summary,
      ]);
      final lists = lesson.blocks.whereType<LessonList>().toList();
      expect(lists.first.items, hasLength(2));
      expect(lists.first.section, LessonSection.practice);
      expect(lists.last.section, LessonSection.summary);
      final bold = lesson.blocks
          .whereType<LessonParagraph>()
          .expand((p) => p.parts)
          .whereType<LessonText>()
          .where((t) => t.bold);
      expect(bold.single.text, 'bold words');
    });

    test('the Arabic section names set the practice and summary parts', () {
      final lesson = LessonDocument.parse(lessonMarkup(language: 'ar'))!;
      expect(
        lesson.blocks.whereType<LessonHeading>().map((h) => h.section),
        contains(LessonSection.summary),
      );
    });

    test('reading time follows the language', () {
      final lesson = LessonDocument.parse(lessonMarkup(paragraphs: 120))!;
      expect(lesson.wordCount, greaterThan(800));
      expect(
        lesson.readingMinutes('ar'),
        greaterThan(lesson.readingMinutes('en')),
      );
      expect(LessonDocument.parse(lessonMarkup())!.readingMinutes('en'), 1);
    });

    for (final (name, broken) in [
      ('no title', lessonMarkup().replaceFirst('@title ', '@nottitle ')),
      ('a marker with no note', lessonMarkup().replaceFirst('[^2]: ', '')),
      (
        'a note with no marker',
        '${lessonMarkup()}\n[^3]: Placeholder unused source.',
      ),
      ('a repeated note', '${lessonMarkup()}\n[^2]: Again.'),
      ('an unknown directive', '${lessonMarkup()}\n::video 1'),
      ('a tag', lessonMarkup().replaceFirst('Opening', '<b>Opening</b>')),
      ('a link', lessonMarkup().replaceFirst('Opening', 'https://x.test')),
      (
        'a markdown link',
        lessonMarkup().replaceFirst('note[^1]', '[a](b)[^1]'),
      ),
      (
        'a verse with no words',
        lessonMarkup().replaceFirst('Placeholder verse words', ''),
      ),
      (
        'a surah out of range',
        lessonMarkup().replaceFirst('::quran 1:1', '::quran 115:1'),
      ),
      ('an empty text', ''),
    ]) {
      test('a lesson with $name is not drawn at all', () {
        expect(LessonDocument.parse(broken), isNull);
      });
    }
  });

  group('session content', () {
    test('a lesson document is kept and read per language', () {
      final content = JourneySessionContent.parse(
        {
          'version': 1,
          'journeyId': 'j',
          'id': 's',
          'documents': [
            {'kind': 'overview', 'language': 'ar', 'plainText': 'نص'},
            {'kind': 'lesson', 'language': 'ar', 'plainText': lessonMarkup()},
            // A kind this version does not know is skipped, the way apps
            // from before `lesson` skip `lesson` and keep the overview.
            {'kind': 'lesson-v2', 'language': 'ar', 'plainText': 'x'},
          ],
        },
        journeyId: 'j',
        sessionId: 's',
      );
      expect(content.documents.map((d) => d.kind), ['overview', 'lesson']);
      expect(content.lesson('ar')?.title, 'Placeholder lesson');
      // Arabic stands in for a missing English lesson, drawn right to left.
      expect(content.lesson('en')?.title, 'Placeholder lesson');
      expect(content.lessonLanguage('en'), 'ar');
      expect(content.text('overview', 'ar'), 'نص');
    });

    test('a lesson that does not parse leaves the older texts in place', () {
      final content = lessonWords('j', 's', en: '<p>broken</p>');
      expect(content.lesson('en'), isNull);
      expect(content.text('overview', 'en'), 'Placeholder overview');
    });
  });

  group('session page', () {
    for (final locale in const [Locale('en'), Locale('ar')]) {
      testWidgets('[$locale] a lesson replaces the short texts, related '
          'material follows it, and the session can still be marked done', (
        tester,
      ) async {
        final store = await pumpMadarApp(
          tester,
          deviceLocales: [locale],
          initialLocation: AppRoutes.journeySession('test-remote', 'S1'),
          additionalOverrides: [
            journeyCatalogProvider.overrideWithValue([sequential]),
            journeySessionContentProvider.overrideWith(
              (_, key) async => lessonWords(
                key.journeyId,
                key.sessionId,
                ar: lessonMarkup(title: 'درس تجريبي', language: 'ar'),
                en: lessonMarkup(),
              ),
            ),
          ],
        );
        final ar = locale.languageCode == 'ar';
        expect(find.byType(JourneyLessonView), findsOneWidget);
        expect(
          find.text(ar ? 'درس تجريبي' : 'Placeholder lesson'),
          findsOneWidget,
        );
        // The lesson title is the page's only title: the bar names the
        // journey, and the session's place sits quietly under the title.
        expect(
          find.descendant(
            of: find.byType(AppBar),
            matching: find.text(ar ? 'رحلة من اللوحة' : 'Dashboard journey'),
          ),
          findsOneWidget,
        );
        expect(find.text(ar ? 'الجلسة الأولى' : 'First session'), findsNothing);
        expect(
          find.text(
            ar ? 'رحلة من اللوحة، الجلسة ١' : 'Dashboard journey · Session 1',
          ),
          findsOneWidget,
        );
        expect(find.textContaining('lesson:'), findsNothing);
        // The overview is not shown twice: the lesson stands in for it.
        expect(
          find.text(ar ? 'نص اختبار للجلسة' : 'Placeholder overview'),
          findsNothing,
        );
        expect(find.byKey(const ValueKey('journey-lesson-practice')), findsOne);
        expect(find.byKey(const ValueKey('journey-lesson-summary')), findsOne);
        expect(
          find.byKey(const ValueKey('journey-lesson-quran-1:1')),
          findsOne,
        );
        expect(
          find.byKey(const ValueKey('journey-lesson-hadith-test:1')),
          findsOne,
        );
        // Related material comes after the notes, never inside the lesson.
        final notes = tester.getTopLeft(
          find.byKey(const ValueKey('journey-lesson-notes')),
        );
        final related = tester.getTopLeft(
          find.byKey(const ValueKey('journey-lesson-related')),
        );
        expect(related.dy, greaterThan(notes.dy));
        expect(
          find.descendant(
            of: find.byType(JourneyLessonView),
            matching: find.byType(ListTile),
          ),
          findsNothing,
        );

        final done = ar ? 'أتممت الجلسة' : 'Mark as done';
        await tester.scrollUntilVisible(
          find.text(done),
          300,
          scrollable: pageScrollable,
        );
        // Related records load on their own and can move the button.
        await tester.pumpAndSettle();
        await tester.ensureVisible(find.text(done));
        await tester.pumpAndSettle();
        await tester.tap(find.text(done));
        await tester.pumpAndSettle();
        expect(
          JourneysStore(store).read('test-remote')?.completedSessions,
          contains('S1'),
        );
      });
    }

    testWidgets('a hadith that carries its own quotes is not wrapped twice, '
        'and Arabic labels use Arabic-Indic digits', (tester) async {
      final markup = lessonMarkup(title: 'درس تجريبي', language: 'ar')
          .replaceFirst('Placeholder collection 1', 'مجموعة تجريبية 12')
          .replaceFirst('Placeholder hadith words', '"كلمات تجريبية"');
      await pumpMadarApp(
        tester,
        deviceLocales: const [Locale('ar')],
        initialLocation: AppRoutes.journeySession('test-remote', 'S1'),
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([sequential]),
          journeySessionContentProvider.overrideWith(
            (_, key) async =>
                lessonWords(key.journeyId, key.sessionId, ar: markup),
          ),
        ],
      );
      expect(find.text('«كلمات تجريبية»'), findsOneWidget);
      expect(find.text('مجموعة تجريبية ١٢'), findsOneWidget);
    });

    testWidgets('a footnote number jumps to its note and back', (tester) async {
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = const Size(360, 640);
      addTearDown(tester.view.reset);
      await pumpMadarApp(
        tester,
        deviceLocales: const [Locale('en')],
        initialLocation: AppRoutes.journeySession('test-remote', 'S1'),
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([sequential]),
          journeySessionContentProvider.overrideWith(
            (_, key) async => lessonWords(
              key.journeyId,
              key.sessionId,
              en: lessonMarkup(paragraphs: 30),
            ),
          ),
        ],
      );
      final note = find.byKey(const ValueKey('journey-lesson-back-1'));
      final screen = tester.view.physicalSize.height;
      expect(tester.getTopLeft(note).dy, greaterThan(screen));

      await tester.tap(find.byKey(const ValueKey('journey-lesson-marker-1')));
      await tester.pumpAndSettle();
      final shown = tester.getTopLeft(note).dy;
      expect(shown, inInclusiveRange(0, screen));

      await tester.tap(note);
      await tester.pumpAndSettle();
      final marker = tester.getTopLeft(
        find.byKey(const ValueKey('journey-lesson-marker-1')),
      );
      expect(marker.dy, inInclusiveRange(0, screen));
    });

    testWidgets('a long lesson fits a small phone without overflow', (
      tester,
    ) async {
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = const Size(320, 568);
      addTearDown(tester.view.reset);
      final long = lessonMarkup(paragraphs: 600);
      expect(long.length, lessThan(lessonMaxLength));
      await pumpMadarApp(
        tester,
        deviceLocales: const [Locale('ar')],
        initialLocation: AppRoutes.journeySession('test-remote', 'S1'),
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([sequential]),
          journeySessionContentProvider.overrideWith(
            (_, key) async =>
                lessonWords(key.journeyId, key.sessionId, ar: long),
          ),
        ],
      );
      expect(find.byType(JourneyLessonView), findsOneWidget);
      await tester.scrollUntilVisible(
        find.byKey(const ValueKey('journey-lesson-notes')),
        2000,
        scrollable: pageScrollable,
        maxScrolls: 400,
      );
      expect(tester.takeException(), isNull);
    });

    for (final dark in [false, true]) {
      testWidgets('[ar, dark: $dark] large text reads without overflow', (
        tester,
      ) async {
        tester.view.devicePixelRatio = 1;
        tester.view.physicalSize = const Size(320, 640);
        tester.platformDispatcher.textScaleFactorTestValue = 2;
        tester.platformDispatcher.platformBrightnessTestValue = dark
            ? Brightness.dark
            : Brightness.light;
        addTearDown(tester.view.reset);
        addTearDown(tester.platformDispatcher.clearAllTestValues);
        await pumpMadarApp(
          tester,
          deviceLocales: const [Locale('ar')],
          initialLocation: AppRoutes.journeySession('test-remote', 'S1'),
          additionalOverrides: [
            journeyCatalogProvider.overrideWithValue([sequential]),
            journeySessionContentProvider.overrideWith(
              (_, key) async => lessonWords(
                key.journeyId,
                key.sessionId,
                ar: lessonMarkup(title: 'درس تجريبي', language: 'ar'),
              ),
            ),
          ],
        );
        expect(find.byType(JourneyLessonView), findsOneWidget);
        await tester.scrollUntilVisible(
          find.byKey(const ValueKey('journey-lesson-notes')),
          300,
          scrollable: pageScrollable,
          maxScrolls: 200,
        );
        expect(tester.takeException(), isNull);
      });
    }

    testWidgets('without a lesson the session page is as before', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        deviceLocales: const [Locale('en')],
        initialLocation: AppRoutes.journeySession('test-remote', 'S1'),
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([sequential]),
          journeySessionContentProvider.overrideWith(
            (_, key) async => lessonWords(key.journeyId, key.sessionId),
          ),
        ],
      );
      expect(find.byType(JourneyLessonView), findsNothing);
      expect(find.text('Placeholder overview'), findsOneWidget);
      expect(
        find.byKey(const ValueKey('journey-lesson-related')),
        findsNothing,
      );
    });
  });

  // Two of the 97 Ramadan drafts quote one hadith twice: the lesson did not
  // open at all (M4-14).
  testWidgets('a lesson that quotes the same hadith or verse twice opens', (
    tester,
  ) async {
    final text = lessonMarkup().replaceFirst(
      '## Optional practical step',
      [
        '::hadith test:1 | Placeholder collection 1',
        'Placeholder hadith words again',
        '',
        '::quran 1:1',
        'Placeholder verse words',
        '',
        '## Optional practical step',
        '',
        '- An earlier placeholder step.',
        '',
        '## Another placeholder section',
        '',
        '## Optional practical step',
      ].join('\n'),
    );
    await pumpMadarApp(
      tester,
      deviceLocales: const [Locale('en')],
      initialLocation: AppRoutes.journeySession('test-remote', 'S1'),
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([sequential]),
        journeySessionContentProvider.overrideWith(
          (_, key) async => lessonWords(key.journeyId, key.sessionId, en: text),
        ),
      ],
    );
    expect(tester.takeException(), isNull);
    // Marking it done builds the page again: nothing is lost or doubled.
    final complete = find.byKey(const ValueKey('journey-session-complete'));
    await tester.scrollUntilVisible(
      complete,
      300,
      scrollable: pageScrollable,
      maxScrolls: 200,
    );
    await tester.pumpAndSettle();
    await tester.tap(complete);
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
    expect(find.textContaining('Placeholder hadith words'), findsNWidgets(2));
    expect(find.textContaining('Placeholder verse words'), findsNWidgets(2));
    expect(find.text('An earlier placeholder step.'), findsOneWidget);
    expect(
      find.byKey(const ValueKey('journey-lesson-hadith-test:1')),
      findsOneWidget,
    );
    expect(
      find.byKey(const ValueKey('journey-lesson-practice')),
      findsOneWidget,
    );
  });
}
