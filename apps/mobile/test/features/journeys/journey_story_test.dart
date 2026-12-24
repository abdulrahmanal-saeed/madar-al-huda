import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_definition.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_schedule.dart';
import 'package:madar_al_huda/features/journeys/domain/lesson_markup.dart';
import 'package:madar_al_huda/features/journeys/presentation/story_parts.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'journey_lesson_test.dart' show lessonMarkup;
import 'journey_plan_screen_test.dart' show sequential;

/// The `story` document: a lesson with pictures and a question. Every word
/// here is an invented placeholder; there is no religious text.
String storyMarkup() => lessonMarkup()
    .replaceFirst(
      '::quran 1:1',
      '::image one-ab12.webp | A placeholder picture\n\n::quran 1:1',
    )
    .replaceFirst(
      '## Summary',
      '::quiz Placeholder question?\n- First answer\n* Second answer\n'
          '- Third answer\n= Placeholder praise\n\n## Summary',
    );

JourneySessionContent storyWords(
  String journey,
  String session,
  String story,
) => JourneySessionContent(
  journeyId: journey,
  sessionId: session,
  documents: [
    (kind: 'overview', language: 'en', text: 'Placeholder overview'),
    (kind: 'lesson', language: 'en', text: lessonMarkup()),
    (kind: 'story', language: 'en', text: story),
  ],
);

void main() {
  test('a story reads its pictures and its question', () {
    final story = LessonDocument.parse(storyMarkup(), story: true)!;
    expect(story.story, isTrue);
    final picture = story.blocks.whereType<LessonPicture>().single;
    expect(picture.file, 'one-ab12.webp');
    expect(picture.description, 'A placeholder picture');
    final question = story.blocks.whereType<LessonQuestion>().single;
    expect(question.answers, ['First answer', 'Second answer', 'Third answer']);
    expect(question.right, 1);
    expect(question.praise, 'Placeholder praise');
  });

  test('a lesson still refuses them, as older apps do', () {
    expect(LessonDocument.parse(storyMarkup()), isNull);
  });

  for (final (name, from, to) in [
    ('no right answer', '* Second', '- Second'),
    ('two right answers', '- First answer', '* First answer'),
    ('no praise', '= Placeholder praise', ''),
    ('a picture from another place', 'one-ab12.webp', '../one-ab12.webp'),
    ('a picture that is not one', 'one-ab12.webp', 'one-ab12.svg'),
  ]) {
    test('a story with $name falls back to its lesson', () {
      final broken = storyMarkup().replaceFirst(from, to);
      expect(LessonDocument.parse(broken, story: true), isNull);
      final shown = storyWords('j', 's', broken).lesson('en')!;
      expect(shown.story, isFalse);
      expect(shown.title, 'Placeholder lesson');
    });
  }

  test('a picture is only ever a file of its own journey', () {
    expect(
      journeyPicture('quran-stories', '001-ab.webp').toString(),
      'https://quran.abdulrahmanalsaeed.com/journey-media/quran-stories/001-ab.webp',
    );
    expect(journeyPicture('quran-stories', '../x.webp'), isNull);
    expect(journeyPicture('../x', '001-ab.webp'), isNull);
  });

  group('an open plan', () {
    JourneyDefinition journey({required bool open}) => JourneyDefinition.parse({
      'id': 'j',
      'version': 1,
      'title': {'ar': 'رحلة', 'en': 'Journey'},
      'category': 'learning',
      'plans': [
        {'id': 'p', 'strategy': 'flexible', if (open) 'open': true},
      ],
      'phases': [
        {
          'id': 'one',
          'sessions': [
            for (var i = 0; i < 5; i++) {'id': 'S$i'},
          ],
        },
      ],
    })!;
    List<JourneySlotState> states(JourneyDefinition d) => JourneySchedule.build(
      d,
      const JourneyEnrollment(journeyId: 'j')
          .start(DateTime(2027), planId: 'p')
          .completeSession('S3', DateTime(2027)),
      now: DateTime(2027, 1, 2),
    ).slots.map((s) => s.state).toList();

    test('opens every session in any order', () {
      final definition = journey(open: true);
      expect(states(definition), [
        JourneySlotState.due,
        JourneySlotState.open,
        JourneySlotState.open,
        JourneySlotState.done,
        JourneySlotState.open,
      ]);
      expect(definition.toJson()['plans'], [
        {'id': 'p', 'strategy': 'flexible', 'open': true},
      ]);
    });

    test('is off unless the journey asks for it', () {
      final definition = journey(open: false);
      expect(states(definition), contains(JourneySlotState.upcoming));
      expect(definition.toJson()['plans'], [
        {'id': 'p', 'strategy': 'flexible'},
      ]);
    });
  });

  Future<void> open(WidgetTester tester, Size size) => pumpMadarApp(
    tester,
    size: size,
    deviceLocales: const [Locale('en')],
    initialLocation: AppRoutes.journeySession('test-remote', 'S1'),
    additionalOverrides: [
      journeyCatalogProvider.overrideWithValue([sequential]),
      journeySessionContentProvider.overrideWith(
        (_, key) async =>
            storyWords(key.journeyId, key.sessionId, storyMarkup()),
      ),
    ],
  );

  testWidgets('the page shows the picture, asks, and folds the sources', (
    tester,
  ) async {
    await open(tester, const Size(360, 3000));
    // The test has no connection: the picture's place says what it shows.
    expect(find.byType(StoryPicture), findsOneWidget);
    expect(find.text('A placeholder picture'), findsOneWidget);
    // No footnote numbers in the words, and the sources stay closed.
    expect(find.byKey(const ValueKey('journey-lesson-marker-1')), findsNothing);
    expect(find.textContaining('Placeholder source one'), findsNothing);
    await tester.tap(find.byKey(const ValueKey('story-sources')));
    await tester.pumpAndSettle();
    expect(find.textContaining('Placeholder source one'), findsOneWidget);

    Finder reply(String words) => find.descendant(
      of: find.byType(StoryQuestion),
      matching: find.text(words),
    );
    await tester.tap(find.byKey(const ValueKey('story-answer-0')));
    await tester.pump();
    expect(reply('Close! Try again.'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('story-answer-1')));
    await tester.pump();
    expect(reply('Placeholder praise'), findsOneWidget);
    expect(reply('Close! Try again.'), findsNothing);
    expect(find.text('We read the story'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('large text fits a small phone', (tester) async {
    tester.platformDispatcher.textScaleFactorTestValue = 2;
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
    await open(tester, const Size(320, 640));
    await tester.drag(find.byType(ListView).first, const Offset(0, -1500));
    await tester.pumpAndSettle();
    expect(tester.takeException(), isNull);
  });
}
