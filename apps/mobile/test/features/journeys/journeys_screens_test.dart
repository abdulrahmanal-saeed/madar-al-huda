import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/app_shell.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/journey_offline_files.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_definition.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:madar_al_huda/features/journeys/presentation/journeys_screens.dart';
import 'package:madar_al_huda/features/reminders/application/reminder_sync.dart';
import 'package:madar_al_huda/features/settings/presentation/settings_screen.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_progress.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/tafsir_journey_policy.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'journeys_app_gaps_test.dart' show calendarJourney, parsed;

/// Offline files that only report their size; nothing touches the disk.
class FakeOfflineFiles implements JourneyOfflineFiles {
  FakeOfflineFiles(this.journeys, {this.sharedBytes = 0});

  Map<String, JourneyOfflineUse> journeys;
  final int sharedBytes;
  final removed = <String>[];

  @override
  bool get available => true;
  @override
  Future<JourneyOfflineUsage> usage() async =>
      JourneyOfflineUsage(journeys: journeys, sharedBytes: sharedBytes);
  @override
  Future<void> removeJourney(String journeyId) async {
    removed.add(journeyId);
    journeys = {...journeys}..remove(journeyId);
  }

  @override
  Future<String?> readSession(String journeyId, String sessionId) async => null;
  @override
  Future<void> saveSession(JourneyOfflineSession session) async {}
  @override
  Future<void> confirm(JourneyOfflineSession session) async {}
  @override
  Future<Uri?> mediaFile(JourneyOfflineMedia media) async => null;
  @override
  Future<void> saveMedia(JourneyOfflineMedia media) async {}
}

/// A placeholder journey: titles only, no religious text.
const testJourney = JourneyDefinition(
  id: 'test-journey',
  version: 1,
  title: JourneyText(ar: 'رحلة اختبار', en: 'Test journey'),
  description: JourneyText(ar: 'وصف اختبار', en: 'Placeholder summary'),
  category: JourneyCategory.learning,
  plans: [
    JourneyPlanOption(
      id: 'test-plan',
      strategy: JourneyScheduleStrategy.sequential,
    ),
  ],
  phases: [
    JourneyPhase(
      id: 'p1',
      sessions: [
        JourneySession(id: 's1'),
        JourneySession(id: 's2'),
        JourneySession(id: 's3'),
        JourneySession(id: 's4', optional: true),
      ],
    ),
  ],
);

const testEntry = JourneyEntry(
  definition: testJourney,
  route: AppRoutes.settings,
);

Future<InMemoryKeyValueStore> seeded({int completed = 0}) async {
  final store = InMemoryKeyValueStore();
  if (completed == 0) return store;
  var enrollment = const JourneyEnrollment(journeyId: 'test-journey')
      .start(DateTime(2026, 12, 1), planId: 'test-plan');
  for (var i = 1; i <= completed; i++) {
    enrollment = enrollment.completeSession('s$i', DateTime(2026, 12, i));
  }
  await JourneysStore(store).write(enrollment);
  return store;
}

void main() {
  group('summaries', () {
    test('count required sessions only', () {
      final none = summarizeJourney(testEntry, null);
      expect(none.state, JourneyEnrollmentState.notStarted);
      expect((none.completed, none.total), (0, 3));

      final enrollment = const JourneyEnrollment(journeyId: 'test-journey')
          .start(DateTime(2026, 12, 1))
          .completeSession('s1', DateTime(2026, 12, 1))
          .completeSession('s4', DateTime(2026, 12, 1));
      final some = summarizeJourney(testEntry, enrollment);
      expect(some.state, JourneyEnrollmentState.active);
      expect((some.completed, some.total), (1, 3));
      expect(some.fraction, closeTo(1 / 3, 1e-9));
    });

    test('the Tafsir Journey is read the way its own screen reads it', () {
      final store = InMemoryKeyValueStore({
        journeyProgressKey: JourneyProgress(
          plan: JourneyPlan.flexible,
          started: DateTime(2026, 12, 1),
          completed: const {1, 2},
        ).encode(),
      });
      final journeys = JourneysStore(store);
      // Progress saved under the original key only, as older versions did.
      expect(journeys.read(tafsirJourneyId), isNull);
      final summary = summarizeJourney(
        tafsirJourneyEntry,
        tafsirJourneyEntry.enrollment(store, journeys),
      );
      expect(summary.state, JourneyEnrollmentState.active);
      expect((summary.completed, summary.total), (2, 120));
    });
  });

  for (final (locale, title, section, state, _, resume) in const [
    (
      Locale('en'),
      'Test journey',
      'Faith journeys',
      '2 of 3',
      'Continue the journey',
      'Continue your journey',
    ),
    (
      Locale('ar'),
      'رحلة اختبار',
      'الرحلات الإيمانية',
      '٢ من ٣',
      'تابع الرحلة',
      'واصل رحلتك',
    ),
  ]) {
    testWidgets(
      '[$locale] Home shows the journeys under the remembrance card',
      (tester) async {
        await pumpMadarApp(
          tester,
          store: await seeded(completed: 2),
          deviceLocales: [locale],
          additionalOverrides: [
            journeyCatalogProvider.overrideWithValue([testEntry]),
          ],
        );
        final home = find.byKey(const ValueKey('home-journeys'));
        await tester.scrollUntilVisible(
          home,
          200,
          scrollable: find.byType(Scrollable).first,
        );
        expect(find.text(section), findsOneWidget);
        expect(
          find.descendant(of: home, matching: find.text(title)),
          findsOneWidget,
        );
        expect(
          find.descendant(of: home, matching: find.text(state)),
          findsOneWidget,
        );
        expect(
          find.byKey(const ValueKey('journey-home-test-journey')),
          findsOneWidget,
        );
        // One session is left for today, so the bar under the cards asks
        // for it.
        expect(
          find.descendant(
            of: home,
            matching: find.byKey(const ValueKey('journey-today-bar')),
          ),
          findsOneWidget,
        );
        expect(
          find.descendant(of: home, matching: find.text(resume)),
          findsOneWidget,
        );
        if (locale.languageCode == 'ar') {
          expect(
            find.descendant(of: home, matching: find.textContaining('·')),
            findsNothing,
          );
        }
      },
    );

    testWidgets('[$locale] the list keeps the dock; a tile opens the journey', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        store: await seeded(completed: 2),
        deviceLocales: [locale],
        initialLocation: AppRoutes.journeys,
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([testEntry]),
        ],
      );
      expect(find.text(section), findsOneWidget);
      final bar = find.byKey(AppShell.navigationBarKey);
      expect(
        find.descendant(of: bar, matching: find.byType(Tooltip)),
        findsNWidgets(5),
      );
      await tester.tap(find.byKey(const ValueKey('journey-tile-test-journey')));
      await tester.pumpAndSettle();
      // No page of its own in between: the journey itself opens.
      expect(find.byType(SettingsScreen), findsOneWidget);
    });

    testWidgets('[$locale] a journey address opens the journey itself', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        store: await seeded(completed: 2),
        deviceLocales: [locale],
        initialLocation: AppRoutes.journey('test-journey'),
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([testEntry]),
        ],
      );
      expect(find.byType(SettingsScreen), findsOneWidget);
    });
  }

  group('Home order', () {
    JourneySummary summary(
      String id,
      JourneyCategory category,
      JourneyEnrollmentState state,
    ) => JourneySummary(
      entry: JourneyEntry(
        definition: JourneyDefinition(
          id: id,
          version: 1,
          title: JourneyText(ar: id, en: id),
          category: category,
          plans: testJourney.plans,
          phases: testJourney.phases,
        ),
        route: AppRoutes.settings,
      ),
      state: state,
      completed: 0,
      total: 3,
    );

    final journeys = [
      summary(
        'done',
        JourneyCategory.learning,
        JourneyEnrollmentState.completed,
      ),
      summary(
        'new',
        JourneyCategory.worship,
        JourneyEnrollmentState.notStarted,
      ),
      summary(
        'season',
        JourneyCategory.season,
        JourneyEnrollmentState.notStarted,
      ),
      summary('quran', JourneyCategory.quran, JourneyEnrollmentState.active),
    ];
    List<String> ids(DateTime today) => [
      for (final item in orderJourneysForHome(journeys, today))
        item.definition.id,
    ];

    test('the journey in progress comes first, finished ones last', () {
      // 1 Rajab 1448 by the civil calendar: Ramadan is not near yet.
      expect(ids(DateTime(2026, 12, 11)), ['quran', 'new', 'season', 'done']);
    });

    test('the seasonal journey leads in Shaban and Ramadan', () {
      // 11 Shaban and 13 Ramadan 1448 by the civil calendar.
      expect(ids(DateTime(2027, 1, 20)), ['season', 'quran', 'new', 'done']);
      expect(ids(DateTime(2027, 2, 20)), ['season', 'quran', 'new', 'done']);
    });
  });

  group('Home cards', () {
    JourneySummary summary({
      JourneyCategory category = JourneyCategory.learning,
      JourneyEnrollmentState state = JourneyEnrollmentState.active,
      int dueToday = 0,
      bool doneToday = false,
      int behind = 0,
    }) => JourneySummary(
      entry: JourneyEntry(
        definition: JourneyDefinition(
          id: 'card',
          version: 1,
          title: const JourneyText(ar: 'رحلة اختبار', en: 'Test journey'),
          category: category,
          plans: testJourney.plans,
          phases: testJourney.phases,
        ),
        route: AppRoutes.settings,
      ),
      state: state,
      completed: state == JourneyEnrollmentState.notStarted ? 0 : 1,
      total: 3,
      dueToday: dueToday,
      doneToday: doneToday,
      behind: behind,
    );

    Future<void> show(WidgetTester tester, JourneySummary item) async {
      await tester.pumpWidget(
        MaterialApp(
          locale: const Locale('en'),
          localizationsDelegates: const [
            AppLocalizations.delegate,
            ...GlobalMaterialLocalizations.delegates,
          ],
          supportedLocales: AppLocalizations.supportedLocales,
          home: Scaffold(
            body: SingleChildScrollView(
              child: Column(
                children: [
                  JourneyHomeCard(summary: item),
                  JourneyTodayBar(summary: item),
                ],
              ),
            ),
          ),
        ),
      );
      await tester.pump();
    }

    String? badge(WidgetTester tester) {
      final found = find.byKey(const ValueKey('journey-badge-card'));
      if (found.evaluate().isEmpty) return null;
      return tester.widget<Text>(found).data;
    }

    testWidgets('a season not yet started says it is coming', (tester) async {
      await show(
        tester,
        summary(
          category: JourneyCategory.season,
          state: JourneyEnrollmentState.notStarted,
        ),
      );
      expect(badge(tester), 'Coming soon');
      expect(find.text('Start preparing'), findsOneWidget);
      expect(find.text('3 sessions'), findsOneWidget);
    });

    testWidgets('missed sessions lead back to the plan, without blame', (
      tester,
    ) async {
      await show(tester, summary(behind: 2, dueToday: 1));
      expect(badge(tester), '2 sessions to catch up');
      expect(find.text('Back to the plan'), findsOneWidget);
      expect(find.text('Today’s session is ready'), findsOneWidget);
    });

    testWidgets('a finished day offers a review of the session', (
      tester,
    ) async {
      await show(tester, summary(doneToday: true));
      expect(badge(tester), 'Today’s session done');
      expect(find.text('Review your session'), findsOneWidget);
    });

    testWidgets('a journey on track just continues', (tester) async {
      await show(tester, summary(dueToday: 1));
      expect(badge(tester), isNull);
      expect(find.text('Continue your journey'), findsOneWidget);
      expect(find.text('1 of 3'), findsOneWidget);
    });
  });

  for (final size in [const Size(320, 700), tabletSize]) {
    testWidgets(
      'Arabic covers share Home equally and open the full list at $size',
      (tester) async {
        final ramadan = JourneyEntry(
          definition: parsed(calendarJourney(id: 'ramadan-v2')),
          route: AppRoutes.settings,
        );
        await pumpMadarApp(
          tester,
          size: size,
          deviceLocales: const [Locale('ar')],
          additionalOverrides: [
            journeyCatalogProvider.overrideWithValue([
              ramadan,
              tafsirJourneyEntry,
            ]),
            journeyOfflineFilesProvider.overrideWithValue(FakeOfflineFiles({})),
          ],
        );
        final more = find.byKey(const ValueKey('home-journeys-all'));
        await tester.scrollUntilVisible(
          more,
          180,
          scrollable: find.byType(Scrollable).first,
        );
        await tester.pumpAndSettle();
        Rect homeCard(String id) =>
            tester.getRect(find.byKey(ValueKey('journey-home-$id')));
        final right = homeCard(tafsirJourneyId);
        final left = homeCard(ramadan.id);
        expect(right.size, left.size);
        expect(right.top, left.top);
        expect(right.left, greaterThan(left.right));
        expect(find.text('عرض المزيد'), findsOneWidget);
        await tester.tap(more);
        await tester.pumpAndSettle();
        expect(find.byType(JourneysScreen), findsOneWidget);
        for (final name in ['tafsir', 'ramadan']) {
          expect(
            find.image(AssetImage('assets/brand/$name-journey-hero.webp')),
            findsOneWidget,
          );
        }
        expect(find.text('خصوصيتك'), findsNothing);
        expect(find.text('تقدمك على جهازك فقط'), findsNothing);
        expect(find.byKey(const ValueKey('journey-privacy')), findsNothing);
        expect(find.text('رحلة مع القرآن'), findsOneWidget);
        expect(find.text('رحلة اختبار'), findsOneWidget);
        final tile = find.byKey(const ValueKey('journey-tile-ramadan-v2'));
        await tester.ensureVisible(tile);
        await tester.tap(tile);
        await tester.pumpAndSettle();
        expect(find.byType(SettingsScreen), findsOneWidget);
      },
    );
  }

  testWidgets('two journeys sit side by side on Home', (tester) async {
    const season = JourneyEntry(
      definition: JourneyDefinition(
        id: 'test-season',
        version: 1,
        title: JourneyText(ar: 'موسم اختبار', en: 'Test season'),
        category: JourneyCategory.season,
        plans: [
          JourneyPlanOption(
            id: 'test-plan',
            strategy: JourneyScheduleStrategy.sequential,
          ),
        ],
        phases: [
          JourneyPhase(
            id: 'p1',
            sessions: [JourneySession(id: 's1')],
          ),
        ],
      ),
      route: AppRoutes.settings,
    );
    await pumpMadarApp(
      tester,
      store: await seeded(completed: 2),
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([testEntry, season]),
      ],
    );
    final home = find.byKey(const ValueKey('home-journeys'));
    await tester.scrollUntilVisible(
      home,
      200,
      scrollable: find.byType(Scrollable).first,
    );
    final first = tester.getRect(
      find.byKey(const ValueKey('journey-home-test-journey')),
    );
    final second = tester.getRect(
      find.byKey(const ValueKey('journey-home-test-season')),
    );
    expect(first.top, second.top);
    expect(first.overlaps(second), isFalse);
    expect(
      tester
          .widget<Text>(find.byKey(const ValueKey('journey-badge-test-season')))
          .data,
      'Coming soon',
    );
  });

  test('an active journey says what today still asks for', () {
    final enrollment = const JourneyEnrollment(journeyId: 'test-journey')
        .start(DateTime(2026, 12, 1), planId: 'test-plan')
        .completeSession('s1', DateTime(2026, 12, 1));
    final open = summarizeJourney(
      testEntry,
      enrollment,
      today: DateTime(2026, 12, 2),
    );
    expect((open.dueToday, open.doneToday, open.behind), (1, false, 0));

    final done = summarizeJourney(
      testEntry,
      enrollment.completeSession('s2', DateTime(2026, 12, 2)),
      today: DateTime(2026, 12, 2),
    );
    expect((done.dueToday, done.doneToday), (0, true));

    // Without a day, or before starting, nothing is asked.
    expect(summarizeJourney(testEntry, enrollment).dueToday, 0);
    expect(
      summarizeJourney(testEntry, null, today: DateTime(2026, 12, 2)).dueToday,
      0,
    );
  });

  testWidgets('Home hides the section when no journey is available', (
    tester,
  ) async {
    await pumpMadarApp(
      tester,
      additionalOverrides: [journeyCatalogProvider.overrideWithValue([])],
    );
    expect(
      find.byKey(const ValueKey('home-journeys'), skipOffstage: false),
      findsNothing,
    );
  });

  testWidgets('the default catalog lists no unpublished journey', (
    tester,
  ) async {
    await pumpMadarApp(tester, initialLocation: AppRoutes.journeys);
    // Neither Tafsir Journey flag is set in tests, and the Ramadan draft
    // is never in the app's catalog.
    expect(find.byKey(const ValueKey('journeys-empty')), findsOneWidget);
    expect(find.byType(JourneyTile), findsNothing);
  });

  testWidgets('an unknown journey id shows a plain message', (tester) async {
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.journey('nope'),
      additionalOverrides: [
        // Read, and nothing in them. Until then the page waits.
        remoteJourneysProvider.overrideWith((_) async => const []),
      ],
    );
    expect(find.byKey(const ValueKey('journey-missing')), findsOneWidget);
  });

  group('reminders', () {
    test('count today and later sessions of active journeys only', () async {
      final store = await seeded(completed: 1);
      final journeys = JourneysStore(store);
      final due = journeySessionsDue(
        [testEntry],
        store,
        journeys,
        DateTime(2026, 12, 11),
        days: 4,
      );
      expect(due, [1, 1, 0, 0]);

      final paused = journeys
          .read('test-journey')!
          .pause(DateTime(2026, 12, 5));
      await journeys.write(paused);
      expect(
        journeySessionsDue(
          [testEntry],
          store,
          journeys,
          DateTime(2026, 12, 11),
        ),
        everyElement(0),
      );
    });

    test('the text names no session and only appears when due', () async {
      final store = await seeded(completed: 1);
      final journeys = JourneysStore(store);
      final reminder = journeyReminder(
        [testEntry],
        store,
        journeys,
        DateTime(2026, 12, 11),
        'ar',
      )!;
      expect(reminder.title, 'رحلتك الإيمانية');
      expect(reminder.body, isNot(contains('رحلة اختبار')));
      expect(reminder.route, testEntry.route);
      expect(
        journeyReminder(
          [testEntry],
          InMemoryKeyValueStore(),
          JourneysStore(InMemoryKeyValueStore()),
          DateTime(2026, 12, 11),
          'en',
        ),
        isNull,
      );
    });
  });

  for (final (locale, privacy, forget, confirm, storage) in const [
    (
      Locale('en'),
      'Your privacy',
      'Remove my progress',
      'Remove',
      'Saved on this device',
    ),
    (Locale('ar'), 'خصوصيتك', 'حذف تقدمي', 'حذف التقدم', 'المحفوظ على الجهاز'),
  ]) {
    testWidgets('[$locale] progress can be removed after a confirm', (
      tester,
    ) async {
      final store = await seeded(completed: 2);
      await pumpMadarApp(
        tester,
        store: store,
        deviceLocales: [locale],
        initialLocation: AppRoutes.journeys,
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([testEntry]),
          journeyOfflineFilesProvider.overrideWithValue(FakeOfflineFiles({})),
        ],
      );
      expect(find.text(privacy), findsNothing);
      final button = find.byKey(const ValueKey('journey-options-test-journey'));
      await tester.scrollUntilVisible(
        button,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.ensureVisible(button);
      await tester.pumpAndSettle();
      await tester.tap(button);
      await tester.pumpAndSettle();
      expect(find.text(forget), findsOneWidget);
      await tester.tap(find.byKey(const ValueKey('journey-forget')));
      await tester.pumpAndSettle();
      expect(JourneysStore(store).read('test-journey'), isNotNull);
      expect(find.text(confirm), findsOneWidget);
      await tester.tap(find.byKey(const ValueKey('journey-confirm')));
      await tester.pumpAndSettle();

      expect(JourneysStore(store).read('test-journey'), isNull);
      expect(button, findsNothing);
    });

    testWidgets('[$locale] the journeys page lists what is saved offline', (
      tester,
    ) async {
      final files = FakeOfflineFiles({
        'test-journey': (sessions: 2, bytes: 3 * 1024 * 1024),
      }, sharedBytes: 1024);
      final store = await seeded(completed: 2);
      await pumpMadarApp(
        tester,
        store: store,
        deviceLocales: [locale],
        initialLocation: AppRoutes.journeys,
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([testEntry]),
          journeyOfflineFilesProvider.overrideWithValue(files),
        ],
      );
      await tester.pumpAndSettle();
      expect(find.text(storage), findsOneWidget);
      final remove = find.byKey(
        const ValueKey('journey-storage-remove-test-journey'),
      );
      await tester.scrollUntilVisible(
        remove,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.tap(remove);
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('journey-confirm')));
      await tester.pumpAndSettle();
      expect(files.removed, ['test-journey']);
      // Progress is untouched by removing files.
      expect(JourneysStore(store).read('test-journey'), isNotNull);
    });
  }

  testWidgets('the storage list hides when nothing is saved', (tester) async {
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.journeys,
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([testEntry]),
        journeyOfflineFilesProvider.overrideWithValue(FakeOfflineFiles({})),
      ],
    );
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('journey-storage')), findsNothing);
  });

  testWidgets('the journey reminder is offered off, only with a journey', (
    tester,
  ) async {
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.reminders,
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([testEntry]),
      ],
    );
    final toggle = find.byKey(
      const ValueKey('reminder-journeys'),
      skipOffstage: false,
    );
    await tester.scrollUntilVisible(
      find.byKey(const ValueKey('reminder-journeys')),
      300,
      scrollable: find.byType(Scrollable).first,
    );
    expect(tester.widget<SwitchListTile>(toggle).value, isFalse);
    expect(
      find.byKey(const ValueKey('reminder-journeys-time'), skipOffstage: false),
      findsNothing,
    );
  });

  testWidgets('no journey reminder without a journey', (tester) async {
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.reminders,
      additionalOverrides: [journeyCatalogProvider.overrideWithValue([])],
    );
    expect(
      find.byKey(const ValueKey('reminder-journeys'), skipOffstage: false),
      findsNothing,
    );
  });
}
