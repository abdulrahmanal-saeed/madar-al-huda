import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/app_shell.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/localization/numbers.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/theme/app_theme.dart';
import 'package:madar_al_huda/core/theme/brand_colors.dart';
import 'package:madar_al_huda/core/theme/brand_palette.dart';
import 'package:madar_al_huda/core/theme/remote_theme.dart';
import 'package:madar_al_huda/core/widgets/settings_button.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_preview.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_definition.dart';
import 'package:madar_al_huda/features/prayer/presentation/prayer_times_screen.dart';
import 'package:madar_al_huda/features/qibla/presentation/qibla_screen.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/settings/presentation/settings_screen.dart';
import 'package:madar_al_huda/features/tools/presentation/tools_screen.dart';
import 'package:madar_al_huda/features/worship/data/daily_reading_plan.dart';
import 'package:madar_al_huda/features/worship/presentation/worship_hub_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../helpers/pump_app.dart';

/// Faults found while reviewing version 10 on a phone.
void main() {
  Future<void> back(WidgetTester tester) async {
    await tester.binding.handlePopRoute();
    await tester.pumpAndSettle();
  }

  int markedTab(WidgetTester tester) => tester
      .widget<AppNavigationFrame>(find.byType(AppNavigationFrame).last)
      .index;

  testWidgets('Back from a tool returns to All tools, then Home', (
    tester,
  ) async {
    await pumpMadarApp(tester, size: const Size(400, 3000));
    await tester.tap(find.byKey(const Key('home-all-tools')));
    await tester.pumpAndSettle();
    for (final (name, screen) in [
      ('Prayer Times', PrayerTimesScreen),
      ('Qibla', QiblaScreen),
    ]) {
      await tester.tap(
        find.descendant(
          of: find.byType(ToolsScreen),
          matching: find.text(name),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.byType(screen), findsOneWidget);
      await back(tester);
      expect(find.byType(ToolsScreen), findsOneWidget);
      expect(find.byType(WorshipHubScreen), findsNothing);
    }
    await back(tester);
    expect(find.byType(HomeScreen), findsOneWidget);
  });

  for (final (route, screen) in [
    (AppRoutes.prayerTimes, PrayerTimesScreen),
    (AppRoutes.qibla, QiblaScreen),
    (AppRoutes.tools, ToolsScreen),
  ]) {
    testWidgets('Back from $route opened by a link goes Home', (tester) async {
      await pumpMadarApp(tester, initialLocation: route);
      expect(find.byType(screen), findsOneWidget);
      await back(tester);
      expect(find.byType(HomeScreen), findsOneWidget);
      expect(find.byType(WorshipHubScreen), findsNothing);
    });

    testWidgets('$route opened by a link shows a back arrow', (tester) async {
      await pumpMadarApp(tester, initialLocation: route);
      await tester.tap(find.byType(BackButton));
      await tester.pumpAndSettle();
      expect(find.byType(HomeScreen), findsOneWidget);
    });
  }

  testWidgets('Settings keeps the tab it was opened from', (tester) async {
    await pumpMadarApp(tester);
    await tester.tap(find.byKey(const Key('settings-button')));
    await tester.pumpAndSettle();
    expect(find.byType(SettingsScreen), findsOneWidget);
    expect(markedTab(tester), 0);
  });

  testWidgets('Home stops at the status bar instead of passing under it', (
    tester,
  ) async {
    tester.view.padding = const FakeViewPadding(top: 48);
    addTearDown(tester.view.reset);
    await pumpMadarApp(tester);
    final list = find.descendant(
      of: find.byType(HomeScreen),
      matching: find.byType(CustomScrollView),
    );
    expect(tester.getTopLeft(list).dy, 48);
  });

  testWidgets('a session to catch up is listed once', (tester) async {
    // A made-up journey whose Ramadan has passed, so both sessions are open.
    final entry = JourneyEntry(
      definition: JourneyDefinition.parse(
        jsonDecode(
          jsonEncode({
            'id': 'past',
            'version': 1,
            'title': {'ar': 'رحلة اختبار', 'en': 'Test journey'},
            'category': 'season',
            'publication': 'published',
            'plans': [
              {
                'id': 'P',
                'strategy': 'conditional-calendar',
                'hijriYear': 1447,
              },
            ],
            'phases': [
              {
                'id': 'before',
                'sessions': [
                  for (final offset in [-2, -1])
                    {
                      'id': 'PRE${offset.abs()}',
                      'title': {'ar': 'جلسة', 'en': 'Session'},
                      'anchor': {
                        'event': 'ramadan-start',
                        'offsetDays': offset,
                      },
                    },
                ],
              },
            ],
          }),
        ),
      )!,
      route: AppRoutes.journeyPlan('past'),
    );
    await pumpMadarApp(
      tester,
      size: const Size(400, 3000),
      initialLocation: AppRoutes.journeyPlan('past'),
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([entry]),
      ],
    );
    expect(find.text('Earlier days'), findsOneWidget);
    for (final id in ['PRE1', 'PRE2']) {
      expect(find.byKey(ValueKey('journey-slot-$id')), findsOneWidget);
    }
  });

  testWidgets('every page of the daily wird can be opened', (tester) async {
    final l10n = lookupAppLocalizations(const Locale('en'));
    await pumpMadarApp(
      tester,
      size: const Size(400, 3000),
      initialLocation: AppRoutes.dailyReading,
      store: InMemoryKeyValueStore({
        DailyReadingPlanController.key: '${MushafEdition.id}|20|0',
      }),
    );
    Finder chip(int page) =>
        find.widgetWithText(ActionChip, l10n.readerPageLabel('$page'));
    expect(chip(7), findsOneWidget);
    expect(chip(8), findsNothing);
    await tester.tap(find.byKey(const Key('daily-reading-more')));
    await tester.pumpAndSettle();
    expect(chip(20), findsOneWidget);
    expect(find.byKey(const Key('daily-reading-more')), findsNothing);
  });

  test('the hadith card leaves out footnote numbers', () {
    expect(
      hadithMatnPreview('نَصٌّ (1) تَجْرِيبِيٌّ (١٢).'),
      'نَصٌّ تَجْرِيبِيٌّ.',
    );
  });

  test('a lone Arabic zero shows as a dash', () {
    expect(bigFigure(decimalFormat('ar').format(0)), '—');
    expect(bigFigure(decimalFormat('ar').format(10)), '١٠');
    expect(bigFigure(decimalFormat('en').format(0)), '0');
  });

  group('everyday colours', () {
    final brand = BrandColors.fallback('regular-light');
    final violet = brand.scheme.primary;
    final terracotta = brand.scheme.secondary;

    ThemeData themeWith(BrandPalette palette) => AppTheme.light(
      remote: RemoteTheme(
        primary: palette.scheme.primary,
        gold: palette.scheme.tertiary,
        background: palette.scheme.surface,
        ink: palette.scheme.onSurface,
        palettes: {'regular-light': palette},
      ),
    );

    void expectVioletFirst(ThemeData theme) {
      expect(theme.colorScheme.primary, violet);
      expect(
        theme.filledButtonTheme.style!.backgroundColor!.resolve({}),
        terracotta,
      );
    }

    test('violet leads and only the main action is warm', () {
      expectVioletFirst(themeWith(brand));
    });

    test('also when a published palette swaps the two', () {
      expectVioletFirst(
        themeWith(
          BrandPalette(
            scheme: brand.scheme.copyWith(
              primary: terracotta,
              secondary: violet,
            ),
            chrome: brand.chrome,
          ),
        ),
      );
    });

    test('a switch that is off has an edge', () {
      final outline = AppTheme.light().switchTheme.trackOutlineColor!;
      expect(outline.resolve({}), isNot(Colors.transparent));
      expect(outline.resolve({WidgetState.selected}), Colors.transparent);
    });
  });

  for (final route in [AppRoutes.adhkar, AppRoutes.academy]) {
    testWidgets('$route has Settings and no language switch', (tester) async {
      await pumpMadarApp(
        tester,
        initialLocation: route,
        deviceLocales: const [Locale('ar')],
      );
      expect(find.byKey(SettingsButton.buttonKey), findsOneWidget);
      expect(find.text('EN'), findsNothing);
    });
  }
}
