import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/app_shell.dart';
import 'package:madar_al_huda/app/deep_links.dart';
import 'package:madar_al_huda/core/content/app_settings.dart';
import 'package:madar_al_huda/core/content/content_status.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/routing/app_sections.dart';
import 'package:madar_al_huda/core/widgets/content_status_panel.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_screen.dart';
import 'package:madar_al_huda/features/prayer/presentation/prayer_times_screen.dart';
import 'package:madar_al_huda/features/qibla/presentation/qibla_screen.dart';
import 'package:madar_al_huda/features/worship/presentation/worship_hub_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

Finder navTab(String label) => find.descendant(
  of: find.byKey(AppShell.navigationBarKey),
  matching: find.byTooltip(label),
);

Map<String, Object?> _feed(Object? academy) => {
  'app': {
    'features': {'academy': ?academy},
  },
};

void main() {
  group('Academy switch in the published feed', () {
    final today = DateTime(2026, 12, 7);

    test('is off without a feed or without the key', () {
      expect(AppSettings.fromFeed(null, today).academyEnabled, isFalse);
      expect(AppSettings.fromFeed(const {}, today).academyEnabled, isFalse);
      expect(AppSettings.fromFeed(_feed(null), today).academyEnabled, isFalse);
      expect(const AppSettings().academyEnabled, isFalse);
    });

    test('turns on only for a literal true', () {
      expect(AppSettings.fromFeed(_feed(true), today).academyEnabled, isTrue);
      for (final value in [
        false,
        'true',
        1,
        'yes',
        const <String, Object?>{},
      ]) {
        expect(
          AppSettings.fromFeed(_feed(value), today).academyEnabled,
          isFalse,
          reason: '$value',
        );
      }
    });

    test('does not change what other switches hide', () {
      final settings = AppSettings.fromFeed({
        'app': {
          'features': {'academy': true, 'qibla': false},
        },
      }, today);
      expect(settings.academyEnabled, isTrue);
      expect(settings.hidden, {AppFeature.qibla});
    });
  });

  group('Academy tab', () {
    testWidgets('unavailable settings allow retry and keep lessons hidden', (
      tester,
    ) async {
      await pumpMadarApp(tester);
      await tester.tap(navTab('Academy'));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('academy-retry')), findsOneWidget);
      expect(find.byKey(AcademyScreen.switchedOnKey), findsNothing);
    });

    testWidgets('replaces Prayer in the dock and is gated by default', (
      tester,
    ) async {
      await pumpMadarApp(tester, managedLibrary: const {});
      expect(navTab('Academy'), findsOneWidget);
      expect(navTab('Prayer'), findsNothing);

      await tester.tap(navTab('Academy'));
      await tester.pumpAndSettle();
      expect(find.byType(AcademyScreen), findsOneWidget);
      expect(find.text('Academy'), findsWidgets);
      // The gated page shows the review status, not any lesson content.
      expect(find.byType(ContentStatusPanel), findsOneWidget);
      expect(find.byKey(AcademyScreen.switchedOnKey), findsNothing);
      expect(AppSection.academy.status, ContentStatus.awaitingScholarlyReview);
      expect(find.byKey(AppShell.navigationBarKey), findsOneWidget);
    });

    testWidgets('opens its own page once the dashboard switches it on', (
      tester,
    ) async {
      await pumpMadarApp(tester, managedLibrary: _feed(true));
      await tester.tap(navTab('Academy'));
      await tester.pumpAndSettle();
      expect(find.byKey(AcademyScreen.switchedOnKey), findsOneWidget);
      expect(find.byType(ContentStatusPanel), findsNothing);
      expect(find.textContaining('No lessons are published yet'), findsOne);
    });

    testWidgets('stays gated when the feed switches it off', (tester) async {
      await pumpMadarApp(tester, managedLibrary: _feed(false));
      await tester.tap(navTab('Academy'));
      await tester.pumpAndSettle();
      expect(find.byType(ContentStatusPanel), findsOneWidget);
      expect(find.byKey(AcademyScreen.switchedOnKey), findsNothing);
    });

    testWidgets('Arabic label sits in the dock', (tester) async {
      await pumpMadarApp(tester, deviceLocales: const [Locale('ar', 'AE')]);
      expect(navTab('الأكاديمية'), findsOneWidget);
      expect(navTab('الصلاة'), findsNothing);
    });
  });

  group('Prayer pages without a tab', () {
    testWidgets('keep their paths and the dock', (tester) async {
      for (final (path, type) in [
        (AppRoutes.worship, WorshipHubScreen),
        (AppRoutes.prayerTimes, PrayerTimesScreen),
        (AppRoutes.qibla, QiblaScreen),
      ]) {
        await pumpMadarApp(tester, initialLocation: path);
        expect(find.byType(type), findsOneWidget, reason: path);
        expect(find.byKey(AppShell.navigationBarKey), findsOneWidget);
      }
    });

    test('paths are unchanged for widgets, reminders and links', () {
      expect(AppRoutes.worship, '/worship');
      expect(AppRoutes.prayerTimes, '/worship/prayer-times');
      expect(AppRoutes.qibla, '/worship/qibla');
      expect(AppRoutes.tabs, [
        AppRoutes.home,
        AppRoutes.quran,
        AppRoutes.adhkar,
        AppRoutes.academy,
        AppRoutes.library,
      ]);
    });

    test('shared links still open them, and the Academy', () {
      Uri link(String path) =>
          Uri.https('quran.abdulrahmanalsaeed.com', '/app$path');
      expect(
        routeForLink(link('/worship/prayer-times')),
        '/worship/prayer-times',
      );
      expect(routeForLink(link('/worship/qibla')), '/worship/qibla');
      expect(routeForLink(link('/academy')), '/academy');
    });
  });
}
