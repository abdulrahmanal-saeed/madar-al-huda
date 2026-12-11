import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/journey_calendar_store.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_definition.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'journeys_app_gaps_test.dart' show calendarEntry;

/// A made-up journey released from the dashboard: two sessions in order.
/// Titles and words are placeholders; there is no religious text.
final sequential = JourneyEntry(
  definition: JourneyDefinition.parse(
    jsonDecode(
      jsonEncode({
        'id': 'test-remote',
        'version': 1,
        'title': {'ar': 'رحلة من اللوحة', 'en': 'Dashboard journey'},
        'category': 'learning',
        'publication': 'published',
        'plans': [
          {'id': 'P', 'strategy': 'sequential'},
        ],
        'phases': [
          {
            'id': 'one',
            'sessions': [
              {
                'id': 'S1',
                'title': {'ar': 'الجلسة الأولى', 'en': 'First session'},
                'blocks': [
                  {'id': 'b1', 'type': 'overview', 'required': true},
                  {'id': 'b2', 'type': 'note', 'required': false},
                  {
                    'id': 'b3',
                    'type': 'link',
                    'ref': {'kind': 'journey-session', 'id': 'S2'},
                  },
                  // Existing published records, opened by their ids.
                  {
                    'id': 'b4',
                    'type': 'link',
                    'ref': {'kind': 'hisn', 'id': 'prayer'},
                  },
                  {
                    'id': 'b5',
                    'type': 'link',
                    'ref': {'kind': 'dua', 'id': 'good-world-hereafter'},
                  },
                ],
              },
              {
                'id': 'S2',
                'title': {'ar': 'الجلسة الثانية', 'en': 'Second session'},
              },
            ],
          },
        ],
      }),
    ),
  )!,
  route: AppRoutes.journeyPlan('test-remote'),
);

JourneySessionContent words(String journey, String session) =>
    JourneySessionContent(
      journeyId: journey,
      sessionId: session,
      documents: const [
        (kind: 'overview', language: 'ar', text: 'نص اختبار للجلسة'),
        (kind: 'overview', language: 'en', text: 'Placeholder overview'),
      ],
    );

void main() {
  for (final (locale, first, overview, done) in const [
    (Locale('en'), 'First session', 'Placeholder overview', 'Mark as done'),
    (Locale('ar'), 'الجلسة الأولى', 'نص اختبار للجلسة', 'أتممت الجلسة'),
  ]) {
    testWidgets('[$locale] a session opens from the plan and is marked done', (
      tester,
    ) async {
      final store = await pumpMadarApp(
        tester,
        deviceLocales: [locale],
        initialLocation: AppRoutes.journeyPlan('test-remote'),
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([sequential]),
          journeySessionContentProvider.overrideWith(
            (_, key) async => words(key.journeyId, key.sessionId),
          ),
        ],
      );
      expect(
        find.byKey(const ValueKey('journey-plan-test-remote')),
        findsOneWidget,
      );
      expect(find.byKey(const ValueKey('journey-plan-status')), findsOne);

      await tester.tap(find.byKey(const ValueKey('journey-slot-S1')).first);
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('journey-session-S1')), findsOneWidget);
      expect(find.text(overview), findsOneWidget);
      // The note has no words this time, so it is left out, not "missing".
      expect(find.text('This part is not available yet.'), findsNothing);
      expect(
        find.text(
          locale.languageCode == 'ar' ? 'الجلسة الثانية' : 'Second session',
        ),
        findsOneWidget,
      );
      expect(find.text(first), findsWidgets);

      await tester.scrollUntilVisible(
        find.text(done),
        200,
        scrollable: pageScrollable,
      );
      await tester.tap(find.text(done));
      await tester.pumpAndSettle();
      final saved = JourneysStore(store).read('test-remote');
      expect(saved?.completedSessions, contains('S1'));
      expect(saved?.planId, 'P');
      expect(
        find.byKey(const ValueKey('journey-session-done')),
        findsOneWidget,
      );
    });
  }

  testWidgets('starting a dashboard journey saves it, then opens the plan', (
    tester,
  ) async {
    final store = await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.journey('test-remote'),
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([sequential]),
      ],
    );
    await tester.tap(find.byKey(const ValueKey('journey-open')));
    await tester.pumpAndSettle();
    expect(
      JourneysStore(store).read('test-remote')?.stateFor(sequential.definition),
      JourneyEnrollmentState.active,
    );
    expect(
      find.byKey(const ValueKey('journey-plan-test-remote')),
      findsOneWidget,
    );
  });

  testWidgets('a calendar journey shows its dates and the way to move them', (
    tester,
  ) async {
    final store = await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.journeyPlan('test-calendar'),
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([calendarEntry]),
      ],
    );
    expect(find.byKey(const ValueKey('journey-plan-line')), findsOneWidget);
    await tester.scrollUntilVisible(
      find.byKey(const ValueKey('journey-dates')),
      300,
      scrollable: pageScrollable,
    );
    expect(find.text('A day later'), findsOneWidget);
    await tester.ensureVisible(find.text('A day later'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('A day later'));
    await tester.pumpAndSettle();
    expect(store.getString(journeyCalendarStorageKey), isNotNull);
    expect(find.textContaining('You adjusted it'), findsOneWidget);
  });

  testWidgets('a session whose day has not come only says when it opens', (
    tester,
  ) async {
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.journeySession('test-calendar', 'EID-1'),
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([calendarEntry]),
        journeySessionContentProvider.overrideWith(
          (_, _) async => throw StateError('must not load'),
        ),
      ],
    );
    expect(
      find.byKey(const ValueKey('journey-session-waiting')),
      findsOneWidget,
    );
    expect(find.textContaining('This session opens on'), findsOneWidget);
    expect(
      find.byKey(const ValueKey('journey-session-complete')),
      findsNothing,
    );
  });

  testWidgets('an unknown session shows a plain message', (tester) async {
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.journeySession('test-remote', 'NOPE'),
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([sequential]),
      ],
    );
    expect(find.byKey(const ValueKey('journey-missing')), findsOneWidget);
  });

  test('the in-memory store used here starts empty', () {
    expect(InMemoryKeyValueStore().getString('anything'), isNull);
  });
}
