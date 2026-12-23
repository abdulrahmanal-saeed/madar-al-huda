import 'dart:convert';

import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_catalog.dart';
import 'package:madar_al_huda/features/home/presentation/worship_now_card.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/worship/application/current_worship_moment.dart';
import 'package:madar_al_huda/features/worship/domain/worship_moment.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/places.dart';
import '../../helpers/pump_app.dart';

/// Seen on the owner's phone at the largest text: «Mornin/g» on a section tile
/// and «Remembranc/e» on the home card. No word may continue on another line.
void _wordsWhole(WidgetTester tester, String title) {
  final texts = find.byWidgetPredicate(
    (w) => w is RichText && w.text.toPlainText() == title,
  );
  expect(texts, findsWidgets, reason: title);
  for (final paragraph in tester.renderObjectList<RenderParagraph>(texts)) {
    for (final word in RegExp(r'\S+').allMatches(title)) {
      final lines = paragraph
          .getBoxesForSelection(
            TextSelection(baseOffset: word.start, extentOffset: word.end),
          )
          .map((box) => box.top.round())
          .toSet();
      expect(
        lines.length,
        lessThan(2),
        reason: '«${word[0]}» of «$title» is on one line',
      );
    }
  }
}

void main() {
  late AdhkarCatalog catalog;
  setUpAll(() async {
    catalog = AdhkarCatalog.fromJson(
      jsonDecode(await rootBundle.loadString('assets/adhkar/catalog.json'))
          as Map<String, Object?>,
    );
  });

  for (final language in ['ar', 'en']) {
    // The page opens with the remembrance of this hour, when it has one: the
    // hour is part of the case, or the result would depend on the time of day.
    for (final hour in [8, 15, 21]) {
      testWidgets('section tiles at large text: $language, $hour:00', (
        tester,
      ) async {
        tester.platformDispatcher.textScaleFactorTestValue = 1.5;
        addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
        await pumpMadarApp(
          tester,
          initialLocation: AppRoutes.adhkar,
          deviceLocales: [Locale(language)],
          size: const Size(360, 1600),
          additionalOverrides: [
            adhkarClockProvider.overrideWith(
              (_) => Stream.value(DateTime(2026, 11, 23, hour)),
            ),
          ],
        );
        expect(tester.takeException(), isNull);
        expect(
          find.byKey(const Key('adhkar-now')),
          hour == 15 ? findsNothing : findsOneWidget,
        );
        for (final moment in WorshipMoment.values) {
          final group = catalog.groups.firstWhere(
            (g) => g.id == moment.groupId,
          );
          _wordsWhole(tester, group.title.inLanguage(language));
        }
      });
    }

    for (final now in WorshipMoment.values) {
      testWidgets('the hub at ${now.name}, large text: $language', (
        tester,
      ) async {
        tester.platformDispatcher.textScaleFactorTestValue = 1.5;
        addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
        await pumpMadarApp(
          tester,
          initialLocation: AppRoutes.adhkar,
          deviceLocales: [Locale(language)],
          size: const Size(360, 1800),
          additionalOverrides: [
            currentWorshipMomentProvider.overrideWithValue(now),
          ],
        );
        expect(tester.takeException(), isNull);
        expect(find.byKey(const Key('adhkar-now')), findsOneWidget);
        final group = catalog.groups.firstWhere((g) => g.id == now.groupId);
        _wordsWhole(tester, group.title.inLanguage(language));
      });
    }

    for (final inHero in [true, false]) {
      testWidgets('the home card at large text: $language, hero $inHero', (
        tester,
      ) async {
        tester.view.devicePixelRatio = 1;
        tester.view.physicalSize = const Size(320, 640);
        tester.platformDispatcher.textScaleFactorTestValue = 1.5;
        addTearDown(tester.view.reset);
        addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
        final schedule = PrayerSchedule.calculate(
          place: placeOf(ManualCity.dubai),
          now: DateTime.utc(2026, 11, 23, 8),
          hanafi: false,
        );
        final asr = schedule.today.firstWhere((e) => e.slot == PrayerSlot.asr);
        await tester.pumpWidget(
          ProviderScope(
            overrides: [
              keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore()),
              adhkarCatalogProvider.overrideWith((ref) async => catalog),
            ],
            child: MaterialApp(
              locale: Locale(language),
              supportedLocales: AppLocalizations.supportedLocales,
              localizationsDelegates: const [
                AppLocalizations.delegate,
                ...GlobalMaterialLocalizations.delegates,
              ],
              home: Scaffold(
                body: Padding(
                  padding: const EdgeInsets.all(32),
                  child: WorshipNowCard(
                    schedule: schedule,
                    now: asr.time.add(const Duration(minutes: 5)),
                    inHero: inHero,
                  ),
                ),
              ),
            ),
          ),
        );
        await tester.pumpAndSettle();
        expect(tester.takeException(), isNull);
        final group = catalog.groups.firstWhere(
          (g) => g.id == WorshipMoment.afterPrayer.groupId,
        );
        _wordsWhole(tester, group.title.inLanguage(language));
      });
    }
  }
}
