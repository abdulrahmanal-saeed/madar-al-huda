import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/features/journeys/presentation/journey_lesson_view.dart';
import 'package:madar_al_huda/features/tafsir_journey/data/journey_offline.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_content.dart';
import 'package:madar_al_huda/features/tafsir_journey/presentation/journey_unit_panel.dart';
import 'package:material_ui/material_ui.dart';

import '../journeys/journey_lesson_test.dart' show lessonMarkup;

const scope = (order: 1, verses: ['1:1', '1:2']);

/// A Tafsir Journey unit with an optional finished lesson per language.
/// Placeholder wording only; there is no religious text.
Map<String, Object?> unit({Object? ar, Object? en}) => {
  'version': 1,
  'visibility': 'private_staging',
  'id': 'QTJ-001',
  'title': {'ar': 'وحدة تجريبية', 'en': 'Test unit'},
  'verses': scope.verses,
  'lessons': {
    'ar': {
      'text': 'نص درس قديم',
      'verses': {'1:1': 'شرح ١', '1:2': 'شرح ٢'},
      'lesson': ?ar,
    },
    'en': {
      'text': 'Older lesson text',
      'verses': {'1:1': 'Explanation one', '1:2': 'Explanation two'},
      'sections': {
        'overview': 'Placeholder overview',
        'vocabulary': [
          {'term': 'Alpha', 'meaning': 'First placeholder', 'verse': '1:1'},
        ],
      },
      'lesson': ?en,
    },
  },
  'activity': '',
  'questionCount': 0,
  'questions': <Object?>[],
  'related': <Object?>[],
};

JourneyUnitContent decode(Map<String, Object?> body) =>
    JourneyUnitContent.decode(
      jsonEncode(body),
      order: 1,
      verses: scope.verses,
      expected: JourneyVisibility.privateStaging,
    );

Future<void> show(
  WidgetTester tester,
  JourneyUnitContent content, {
  Locale locale = const Locale('en'),
  ThemeMode mode = ThemeMode.light,
}) async {
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        journeyContentProvider(scope).overrideWith(
          (_) async =>
              (content: content, json: '{}', saved: false, offline: false),
        ),
      ],
      child: MaterialApp(
        locale: locale,
        themeMode: mode,
        theme: ThemeData(),
        darkTheme: ThemeData(brightness: Brightness.dark),
        localizationsDelegates: const [
          AppLocalizations.delegate,
          ...GlobalMaterialLocalizations.delegates,
        ],
        supportedLocales: AppLocalizations.supportedLocales,
        home: const Scaffold(
          body: SingleChildScrollView(
            child: JourneyUnitPanel(
              query: scope,
              ayah: '1:2',
              completed: false,
              showTitle: false,
            ),
          ),
        ),
      ),
    ),
  );
  await tester.pumpAndSettle();
}

void main() {
  group('decode', () {
    test('a finished lesson is optional and read per language', () {
      expect(decode(unit()).documents, isEmpty);
      final both = decode(
        unit(
          ar: lessonMarkup(title: 'درس تجريبي', language: 'ar'),
          en: lessonMarkup(),
        ),
      );
      expect(both.lessonDocument('ar')?.title, 'درس تجريبي');
      expect(both.lessonDocument('en')?.title, 'Placeholder lesson');
    });

    test('one language stands in for a missing other', () {
      final only = decode(unit(ar: lessonMarkup(language: 'ar')));
      expect(only.lessonDocument('en'), isNotNull);
      expect(only.lessonLanguage('en'), 'ar');
      expect(only.lessonLanguage('ar'), 'ar');
    });

    test('a lesson that is not text rejects the unit', () {
      expect(() => decode(unit(en: 42)), throwsFormatException);
    });

    test('a lesson that does not parse leaves the older texts in place', () {
      final broken = decode(unit(en: 'no title here'));
      expect(broken.documents, isEmpty);
      expect(broken.lessons['en']!.text, 'Older lesson text');
    });
  });

  group('unit panel', () {
    testWidgets('the lesson is read as one chapter, with the title once', (
      tester,
    ) async {
      await show(tester, decode(unit(en: lessonMarkup())));
      expect(find.byType(JourneyLessonView), findsOneWidget);
      expect(find.text('Placeholder lesson'), findsOneWidget);
      expect(find.text('Test unit'), findsNothing);
      expect(find.text('Tafsir journey · Unit 1'), findsOneWidget);
      // The lesson stands in for the parts it already holds.
      expect(find.text('Overview'), findsNothing);
      expect(find.text('Explanation two'), findsNothing);
      expect(find.text('Lesson text'), findsNothing);
      // What it does not hold stays.
      expect(find.text('Vocabulary'), findsOneWidget);
      for (final key in [
        'journey-lesson-minutes',
        'journey-lesson-quran-1:1',
        'journey-lesson-practice',
        'journey-lesson-summary',
        'journey-lesson-notes',
      ]) {
        expect(find.byKey(ValueKey(key)), findsOneWidget, reason: key);
      }
      // Reading order: minutes, body, practice, summary, notes.
      double top(String key) => tester.getTopLeft(find.byKey(ValueKey(key))).dy;
      expect(
        top('journey-lesson-minutes'),
        lessThan(top('journey-lesson-quran-1:1')),
      );
      expect(
        top('journey-lesson-practice'),
        lessThan(top('journey-lesson-summary')),
      );
      expect(
        top('journey-lesson-summary'),
        lessThan(top('journey-lesson-notes')),
      );
      expect(find.textContaining('QTJ-'), findsNothing);
    });

    testWidgets('without a lesson the unit is as before', (tester) async {
      await show(tester, decode(unit()));
      expect(find.byType(JourneyLessonView), findsNothing);
      expect(find.text('Overview'), findsOneWidget);
      expect(find.text('Explanation two'), findsOneWidget);
      expect(find.text('Lesson text'), findsOneWidget);
    });

    for (final mode in [ThemeMode.light, ThemeMode.dark]) {
      testWidgets('[ar, $mode] large text on a small phone has no overflow', (
        tester,
      ) async {
        tester.view.devicePixelRatio = 1;
        tester.view.physicalSize = const Size(320, 640);
        tester.platformDispatcher.textScaleFactorTestValue = 2;
        addTearDown(tester.view.reset);
        addTearDown(tester.platformDispatcher.clearAllTestValues);
        await show(
          tester,
          decode(
            unit(
              ar: lessonMarkup(title: 'درس تجريبي', language: 'ar'),
            ),
          ),
          locale: const Locale('ar'),
          mode: mode,
        );
        expect(find.text('درس تجريبي'), findsOneWidget);
        expect(find.text('ختمة التفسير، الوحدة ١'), findsOneWidget);
        expect(tester.takeException(), isNull);
      });
    }
  });
}
