import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/academy/data/academy_data.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_catalog.dart';
import 'package:madar_al_huda/features/home/data/daily_duas.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_definition.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:madar_al_huda/features/journeys/presentation/journey_blocks.dart';
import 'package:madar_al_huda/features/journeys/presentation/journey_calendar_labels.dart';
import 'package:madar_al_huda/features/journeys/presentation/journeys_screens.dart';
import 'package:madar_al_huda/features/library/domain/library_sections.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:material_ui/material_ui.dart';

/// A made-up calendar journey: three days before Ramadan, every night of
/// Ramadan (the thirtieth only when the month has one) and two days from
/// Eid. Titles are placeholders; there is no religious text.
Map<String, Object?> calendarJourney({
  String id = 'test-calendar',
  String publication = 'published',
}) => {
  'id': id,
  'version': 1,
  'title': {'ar': 'رحلة اختبار', 'en': 'Test calendar journey'},
  'category': 'season',
  'publication': publication,
  'plans': [
    {'id': 'TEST-CAL', 'strategy': 'conditional-calendar'},
  ],
  'phases': [
    {
      'id': 'before',
      'sessions': [
        for (final offset in [-3, -2, -1])
          {
            'id': 'PRE${offset.abs()}',
            'title': {'ar': 'جلسة $offset', 'en': 'Session $offset'},
            'anchor': {'event': 'ramadan-start', 'offsetDays': offset},
          },
      ],
    },
    {
      'id': 'nights',
      'sessions': [
        for (var day = 1; day <= 30; day++)
          {
            'id': 'NIGHT-$day',
            'title': {'ar': 'ليلة $day', 'en': 'Night $day'},
            'anchor': {
              'event': 'ramadan-start',
              'offsetDays': day - 1,
              if (day == 30) 'condition': 'month-has-30-days',
            },
          },
      ],
    },
    {
      'id': 'after',
      'sessions': [
        {
          'id': 'EID-0',
          'anchor': {'event': 'eid-al-fitr'},
        },
        {
          'id': 'EID-1',
          'anchor': {'event': 'eid-al-fitr', 'offsetDays': 1},
        },
      ],
    },
  ],
};

JourneyDefinition parsed(Map<String, Object?> raw) =>
    JourneyDefinition.parse(jsonDecode(jsonEncode(raw)))!;

final calendarEntry = JourneyEntry(
  definition: parsed(calendarJourney()),
  route: AppRoutes.journeyPlan('test-calendar'),
);

/// 1448's civil Ramadan begins on 8 February 2027.
final ramadanStart = DateTime(2027, 2, 8);

Future<void> pumpBlocks(
  WidgetTester tester,
  Widget child, {
  List<dynamic> overrides = const [],
  Locale locale = const Locale('en'),
}) async {
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        mushafEditionProvider.overrideWith(
          (_) => Completer<MushafEdition>().future,
        ),
        ...overrides.cast(),
      ],
      child: MaterialApp(
        locale: locale,
        supportedLocales: const [Locale('en'), Locale('ar')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: Scaffold(body: SingleChildScrollView(child: child)),
      ),
    ),
  );
  await tester.pumpAndSettle();
}

JourneyContentBlock ref(String kind, String id) => JourneyContentBlock(
  id: 'b-$kind',
  type: kind,
  reference: JourneyContentReference(kind: kind, id: id),
);

const unavailable = 'This part is not available yet.';

/// Renders [build] inside a context of [locale].
Future<String?> label(
  WidgetTester tester,
  String? Function(BuildContext context) build, {
  Locale locale = const Locale('en'),
}) async {
  String? value;
  await tester.pumpWidget(
    MaterialApp(
      locale: locale,
      supportedLocales: const [Locale('en'), Locale('ar')],
      localizationsDelegates: GlobalMaterialLocalizations.delegates,
      home: Builder(
        builder: (context) {
          value = build(context);
          return const SizedBox.shrink();
        },
      ),
    ),
  );
  return value;
}

void main() {
  group('journeys from the server', () {
    Map<String, Object?> row(Map<String, Object?> definition, {Object? id}) => {
      'id': id ?? definition['id'],
      'definition': definition,
    };

    test('only released journeys that validate are listed', () {
      final journeys = parseRemoteJourneys(
        jsonDecode(
          jsonEncode({
            'version': 1,
            'journeys': [
              {
                ...row(calendarJourney(id: 'b-journey')),
                'homePriority': 5,
                'homeVisible': false,
              },
              row(calendarJourney(id: 'a-journey')),
              row(calendarJourney(id: 'draft', publication: 'draft')),
              row(calendarJourney(id: 'quran-tafsir')),
              row(calendarJourney(id: 'mismatch'), id: 'other'),
              row(calendarJourney(id: 'a-journey')),
              {'id': 'broken', 'definition': 'not a journey'},
            ],
          }),
        ),
      );
      expect(journeys.map((journey) => journey.id), ['b-journey', 'a-journey']);
      expect(journeys.first.homeVisible, isFalse);
      expect(journeys.last.homeVisible, isTrue);
    });

    test('an unknown feed is refused so the saved copy stays', () {
      expect(
        () => parseRemoteJourneys({'version': 2, 'journeys': <Object?>[]}),
        throwsFormatException,
      );
      expect(() => parseRemoteJourneys('nope'), throwsFormatException);
    });

    test('session words are checked against the session asked for', () {
      Map<String, dynamic> content({
        String id = 'S1',
        int version = 1,
      }) => jsonDecode(
        jsonEncode({
          'version': version,
          'journeyId': 'test-calendar',
          'id': id,
          'title': {'ar': 'عنوان', 'en': 'Title'},
          'documents': [
            {'kind': 'overview', 'language': 'ar', 'plainText': 'نص اختبار'},
            {
              'kind': 'vocabulary',
              'language': 'en',
              'plainText': 'Term: Placeholder meaning\nno colon\n: x',
            },
            {'kind': 'script', 'language': 'en', 'plainText': 'never shown'},
            {'kind': 'note', 'language': 'fr', 'plainText': 'non'},
          ],
        }),
      ) as Map<String, dynamic>;
      final words = JourneySessionContent.parse(
        content(),
        journeyId: 'test-calendar',
        sessionId: 'S1',
      );
      expect(words.documents, hasLength(2));
      expect(words.text('overview', 'ar'), 'نص اختبار');
      // English falls back to the reviewed Arabic.
      expect(words.text('overview', 'en'), 'نص اختبار');
      expect(words.text('note', 'en'), isNull);
      expect(words.vocabulary('en'), [
        (term: 'Term', meaning: 'Placeholder meaning'),
      ]);
      for (final bad in [content(id: 'S2'), content(version: 2)]) {
        expect(
          () => JourneySessionContent.parse(
            bad,
            journeyId: 'test-calendar',
            sessionId: 'S1',
          ),
          throwsFormatException,
        );
      }
    });

    test('the feed addresses stay on the site and are fixed', () {
      expect(journeysFeedUrl.queryParameters, {'feed': 'journeys'});
      expect(journeySessionUrl('test-calendar', 'S1').queryParameters, {
        'feed': 'journey-session',
        'journey': 'test-calendar',
        'session': 'S1',
      });
    });
  });

  group('calendar journeys on Home', () {
    JourneySummary at(DateTime now, {JourneyEnrollment? enrollment}) =>
        summarizeJourney(calendarEntry, enrollment, today: now);

    test('counts down to the first session, then follows the month', () {
      final before = at(DateTime(2027, 1, 26, 12));
      expect(before.state, JourneyEnrollmentState.notStarted);
      expect(before.calendar?.daysUntil, 10);

      final night5 = at(DateTime(2027, 2, 12, 12));
      expect(night5.calendar?.daysUntil, isNull);
      expect(night5.calendar?.event, JourneyCalendarEvent.ramadanStart);
      expect(night5.calendar?.dayOffset, 4);
      expect(night5.calendar?.phase?.id, 'nights');

      final eve = at(DateTime(2027, 2, 6, 12));
      expect(eve.calendar?.phase?.id, 'before');
      expect(eve.calendar?.dayOffset, -2);
    });

    test('missed days count only once the journey is started', () {
      final started = const JourneyEnrollment(journeyId: 'test-calendar')
          .start(DateTime(2027, 1, 1), planId: 'TEST-CAL');
      final now = DateTime(2027, 2, 12, 12);
      expect(at(now).behind, 0);
      final active = at(now, enrollment: started);
      expect(active.state, JourneyEnrollmentState.active);
      expect(active.behind, greaterThan(0));
      expect(active.dueToday, 1);
      final done = at(now, enrollment: started.completeSession('NIGHT-5', now));
      expect(done.doneToday, isTrue);
      expect(done.completed, 1);
    });

    test('calendar sessions count in the reminder on their own day', () {
      final store = InMemoryKeyValueStore();
      final due = journeySessionsDue(
        [calendarEntry],
        store,
        JourneysStore(store),
        DateTime(2027, 2, 12, 12),
        days: 3,
      );
      // Not started: nothing is counted.
      expect(due, [0, 0, 0]);
    });

    testWidgets('labels in both languages', (tester) async {
      final before = at(DateTime(2027, 1, 26, 12));
      final night5 = at(DateTime(2027, 2, 12, 12));
      final eid = at(DateTime(2027, 3, 10, 12));
      final eid2 = at(DateTime(2027, 3, 11, 12));
      final pre = at(DateTime(2027, 2, 6, 12));
      const ar = Locale('ar');

      expect(
        await label(tester, (c) => journeyCountdownBadge(c, before)),
        'In 10 days',
      );
      expect(
        await label(
          tester,
          (c) => journeyCountdownBadge(c, before),
          locale: ar,
        ),
        'بعد ١٠ أيام',
      );
      expect(
        await label(tester, (c) => journeyCalendarLine(c, before)),
        'Starts in 10 days',
      );
      expect(
        await label(tester, (c) => journeyCalendarLine(c, night5), locale: ar),
        'اليوم ٥ من رمضان',
      );
      expect(
        await label(tester, (c) => journeyCalendarLine(c, night5)),
        'Day 5 of Ramadan',
      );
      expect(
        await label(tester, (c) => journeyCalendarLine(c, pre), locale: ar),
        'رمضان بعد يومين',
      );
      expect(
        await label(tester, (c) => journeyCalendarLine(c, eid), locale: ar),
        'يوم العيد',
      );
      expect(
        await label(tester, (c) => journeyCalendarLine(c, eid2)),
        'Eid, day 2',
      );
      expect(
        await label(tester, (c) => journeyInDays(c, 1), locale: ar),
        'غدًا',
      );
      expect(
        await label(tester, (c) => journeyInDays(c, 12), locale: ar),
        'بعد ١٢ يومًا',
      );
      final phases = calendarEntry.definition.phases;
      expect(
        await label(
          tester,
          (c) => [
            for (final (i, phase) in phases.indexed)
              journeyPhaseTitle(c, phase, i),
          ].join('|'),
          locale: ar,
        ),
        'قبل رمضان|رمضان|العيد وما بعده',
      );
      expect(
        await label(tester, (c) => journeyDayLabel(c, ramadanStart)),
        'Monday, February 8',
      );
    });

    Future<void> card(WidgetTester tester, JourneySummary summary) async {
      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: SingleChildScrollView(
              child: JourneyHomeCard(summary: summary),
            ),
          ),
        ),
      );
      await tester.pump();
    }

    testWidgets(
      'Ramadan cover preserves dates, progress and actions on a phone',
      (tester) async {
        await tester.binding.setSurfaceSize(const Size(320, 640));
        addTearDown(() => tester.binding.setSurfaceSize(null));
        const id = 'ramadan-v2';
        final entry = JourneyEntry(
          definition: parsed(calendarJourney(id: id)),
          route: AppRoutes.journeyPlan(id),
        );
        const cover = AssetImage('assets/brand/ramadan-journey-hero.webp');
        await card(
          tester,
          summarizeJourney(entry, null, today: DateTime(2027, 1, 26, 12)),
        );
        expect(find.image(cover), findsOneWidget);
        expect(find.text('In 10 days'), findsOneWidget);
        expect(find.text('Start preparing'), findsOneWidget);
        await card(
          tester,
          JourneySummary(
            entry: entry,
            state: JourneyEnrollmentState.active,
            completed: 7,
            total: 97,
            doneToday: true,
            calendar: at(DateTime(2027, 2, 12, 12)).calendar,
          ),
        );
        expect(find.image(cover), findsOneWidget);
        expect(find.text('7 of 97'), findsOneWidget);
        expect(find.text('Day 5 of Ramadan'), findsOneWidget);
        expect(find.text('Today’s session done'), findsOneWidget);
        expect(find.text('Review your session'), findsOneWidget);
        expect(tester.takeException(), isNull);
        await card(tester, at(DateTime(2027, 2, 12, 12)));
        expect(find.image(cover), findsNothing);
      },
    );

    testWidgets('a cover chosen by the owner is drawn, else the built-in one', (
      tester,
    ) async {
      await tester.binding.setSurfaceSize(const Size(320, 640));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      final url = Uri.https('example.org', '/one.webp');
      final chosen = JourneyEntry(
        definition: parsed(calendarJourney(id: 'made-one')),
        route: AppRoutes.journeyPlan('made-one'),
        cover: url,
      );
      await card(tester, summarizeJourney(chosen, null));
      expect(find.image(NetworkImage('$url')), findsOneWidget);
      // The picture cannot be loaded here; the words are all still there.
      await tester.pump();
      expect(tester.takeException(), isNull);
      final plain = JourneyEntry(
        definition: chosen.definition,
        route: chosen.route,
      );
      await card(tester, summarizeJourney(plain, null));
      expect(find.byType(Image), findsNothing);
      final replaced = JourneyEntry(
        definition: parsed(calendarJourney(id: 'ramadan-v2')),
        route: AppRoutes.journeyPlan('ramadan-v2'),
        cover: url,
      );
      await card(tester, summarizeJourney(replaced, null));
      await tester.pump();
      expect(find.image(NetworkImage('$url')), findsOneWidget);
    });

    test('only a picture of the journeys folder is accepted as a cover', () {
      expect(
        '${journeyCover('/journey-media/one/cover.webp')}',
        'https://quran.abdulrahmanalsaeed.com/journey-media/one/cover.webp',
      );
      for (final bad in [
        null,
        7,
        '',
        'https://example.org/a.webp',
        '//example.org/a.webp',
        '/journey-media/../admin/a.webp',
        '/journey-media/one/../../a.webp',
        '/journey-media/one/a.svg',
        '/other/one/a.webp',
        '/journey-media/one/a.webp?x=1',
      ]) {
        expect(journeyCover(bad), isNull, reason: '$bad');
      }
    });

    testWidgets('the card counts down, then shows the day of Ramadan', (
      tester,
    ) async {
      await card(tester, at(DateTime(2027, 1, 26, 12)));
      expect(
        tester
            .widget<Text>(
              find.byKey(const ValueKey('journey-badge-test-calendar')),
            )
            .data,
        'In 10 days',
      );
      expect(find.text('Start preparing'), findsOneWidget);
      expect(
        find.byKey(const ValueKey('journey-calendar-test-calendar')),
        findsNothing,
      );

      await card(tester, at(DateTime(2027, 2, 12, 12)));
      expect(
        find.byKey(const ValueKey('journey-badge-test-calendar')),
        findsNothing,
      );
      expect(find.text('Day 5 of Ramadan'), findsOneWidget);
      // Ramadan has begun, so the button no longer speaks of preparing.
      expect(find.text('Start the journey'), findsOneWidget);
    });
  });

  group('the other content kinds', () {
    late AdhkarCatalog adhkar;

    setUpAll(() async {
      TestWidgetsFlutterBinding.ensureInitialized();
      adhkar = AdhkarCatalog.fromJson(
        jsonDecode(await rootBundle.loadString('assets/adhkar/catalog.json'))
            as Map<String, Object?>,
      );
    });

    testWidgets('a dhikr and a Hisn topic open by their stable ids', (
      tester,
    ) async {
      final entry = adhkar.groups.first.entries.first;
      final topic = adhkar.hisnTopics.firstWhere((topic) => topic.id != null);
      await pumpBlocks(
        tester,
        Column(
          children: [
            JourneyBlockView(block: ref('adhkar', entry.id)),
            JourneyBlockView(block: ref('hisn', topic.id!)),
            JourneyBlockView(block: ref('adhkar', 'no-such-dhikr')),
            JourneyBlockView(block: ref('hisn', 'no-such-topic')),
          ],
        ),
        overrides: [adhkarCatalogProvider.overrideWith((_) => adhkar)],
      );
      expect(find.text(entry.title.en), findsOneWidget);
      expect(find.text(topic.title.en), findsOneWidget);
      expect(find.text(unavailable), findsNWidgets(2));
    });

    testWidgets('a published dua shows with its source; a verse dua opens', (
      tester,
    ) async {
      final dua = bundledDailyDuas.first;
      await pumpBlocks(
        tester,
        Column(
          children: [
            JourneyBlockView(block: ref('dua', dua.id)),
            JourneyBlockView(block: ref('dua', '2:201')),
            JourneyBlockView(block: ref('dua', 'not-published')),
          ],
        ),
        overrides: [
          dailyDuasProvider.overrideWith((_) async => bundledDailyDuas),
        ],
      );
      expect(find.text(dua.ar), findsOneWidget);
      expect(find.text(dua.sourceEn), findsOneWidget);
      expect(find.text('Read in the Mushaf'), findsOneWidget);
      expect(find.text(unavailable), findsOneWidget);
    });

    testWidgets('tafsir and recitation point at real verses only', (
      tester,
    ) async {
      await pumpBlocks(
        tester,
        Column(
          children: [
            JourneyBlockView(block: ref('tafsir', 'muyassar:2:183')),
            JourneyBlockView(block: ref('recitation', '1:1-7')),
            JourneyBlockView(block: ref('tafsir', 'muyassar:200:1')),
            JourneyBlockView(block: ref('tafsir', '2:183')),
            JourneyBlockView(block: ref('recitation', 'reciter-1')),
          ],
        ),
      );
      expect(find.text('Tafsir of the verse'), findsOneWidget);
      expect(find.text('Surah 2, verse 183'), findsOneWidget);
      expect(find.text('Listen to the verses'), findsOneWidget);
      expect(find.text(unavailable), findsNWidgets(3));
    });

    testWidgets('academy parts that are not published are not guessed', (
      tester,
    ) async {
      await pumpBlocks(
        tester,
        Column(
          children: [
            JourneyBlockView(block: ref('academy-activity', 'INT-01-A01')),
            JourneyBlockView(block: ref('academy-assessment', 'EXAM-1')),
            JourneyBlockView(block: ref('academy-assessment', 'quiz:L1')),
          ],
        ),
        overrides: [
          academyCatalogProvider.overrideWith((_) => AcademyCatalog.empty),
        ],
      );
      expect(find.text(unavailable), findsNWidgets(3));
    });

    testWidgets('a link to another session of the journey uses its title', (
      tester,
    ) async {
      await pumpBlocks(
        tester,
        Column(
          children: [
            JourneyBlockView(
              block: ref('journey-session', 'NIGHT-3'),
              definition: calendarEntry.definition,
            ),
            JourneyBlockView(
              block: ref('journey-session', 'NIGHT-99'),
              definition: calendarEntry.definition,
            ),
            JourneyBlockView(block: ref('journey-session', 'NIGHT-3')),
          ],
        ),
      );
      expect(find.text('Night 3'), findsOneWidget);
      expect(find.text(unavailable), findsNWidgets(2));
    });

    test('a library reference finds its published season and episode', () {
      const season = 'season-0123456789abcdef';
      final feed = {
        'appearance': {
          'sections': [
            {
              'id': 'series-a',
              'kind': 'links',
              'title': {'ar': 'قسم', 'en': 'Section'},
              'seasons': [
                {
                  'id': season,
                  'title': {'ar': 'موسم', 'en': 'Season'},
                  'episodes': [
                    {
                      'id': 'ep-1',
                      'number': 3,
                      'title': {'ar': 'حلقة', 'en': 'Episode'},
                      'media': {
                        'audio': {
                          'file': 'Library-${'a' * 32}.mp3',
                          'bytes': 4096,
                        },
                      },
                    },
                    {
                      // No media: the library does not show it.
                      'id': 'ep-2',
                      'number': 4,
                      'title': {'ar': 'حلقة', 'en': 'Episode'},
                      'media': <String, Object?>{},
                    },
                  ],
                },
              ],
            },
          ],
        },
      };
      final sections = librarySectionsFrom(feed);
      ({String season, int? episode})? find(String id) =>
          switch (journeyLibraryTarget(id, feed, sections)) {
            final target? => (season: target.seasonId, episode: target.episode),
            null => null,
          };
      expect(find('series-a/ep-1'), (season: season, episode: 3));
      expect(find('series-a/$season/ep-1'), (season: season, episode: 3));
      expect(find('series-a/$season'), (season: season, episode: null));
      expect(find('series-a/ep-2'), isNull);
      expect(find('series-a/season-ffffffffffffffff/ep-1'), isNull);
      expect(find('series-b/ep-1'), isNull);
      expect(find('ep-1'), isNull);
    });

    test('the dashboard counts as shown only kinds the app shows', () {
      final php = File('../../hosting/admin/journeys-ramadan-v2.php')
          .readAsStringSync();
      final list = RegExp(r'const RV2_APP_RENDERS = \[([^\]]*)\]')
          .firstMatch(php)![1]!;
      final kinds = RegExp(r"'([a-z-]+)'").allMatches(list).map((m) => m[1]);
      expect(kinds, isNotEmpty);
      expect(journeyRenderedKinds, containsAll(kinds));
    });
  });
}
