import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_definition.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

/// A long plan through the Qur'an folds under its surahs. Titles are
/// placeholders; there is no religious text.
final _long = JourneyEntry(
  definition: JourneyDefinition.parse(
    jsonDecode(
      jsonEncode({
        'id': 'long',
        'version': 1,
        'title': {'ar': 'رحلة طويلة', 'en': 'Long journey'},
        'category': 'quran',
        'publication': 'published',
        'plans': [
          {'id': 'P', 'strategy': 'sequential'},
        ],
        'phases': [
          {
            'id': 'one',
            'sessions': [
              for (var surah = 1; surah <= 2; surah++)
                for (var part = 1; part <= 20; part++)
                  {
                    'id': 'S00$surah-${part.toString().padLeft(2, '0')}',
                    'title': {
                      'ar': 'جلسة $surah-$part',
                      'en': 'Session $surah-$part',
                    },
                  },
            ],
          },
        ],
      }),
    ),
  )!,
  route: AppRoutes.journeyPlan('long'),
);

/// One phase for each surah, as the Qur'an journey is published.
final _surahs = JourneyEntry(
  definition: JourneyDefinition.parse(
    jsonDecode(
      jsonEncode({
        'id': 'surahs',
        'version': 1,
        'title': {'ar': 'رحلة السور', 'en': 'Surah journey'},
        'category': 'quran',
        'publication': 'published',
        'plans': [
          {'id': 'P', 'strategy': 'sequential'},
        ],
        'phases': [
          for (final (surah, name, count) in [
            (1, 'Surah one', 1),
            (2, 'Surah two', 31),
          ])
            {
              'id': 'surah-00$surah',
              'title': {'ar': name, 'en': name},
              'sessions': [
                for (var part = 1; part <= count; part++)
                  {
                    'id': 'S00$surah-${part.toString().padLeft(2, '0')}',
                    'title': {
                      'ar': 'جلسة $surah-$part',
                      'en': 'Session $surah-$part',
                    },
                  },
              ],
            },
        ],
      }),
    ),
  )!,
  route: AppRoutes.journeyPlan('surahs'),
);

void main() {
  testWidgets('only the surah being read is open', (tester) async {
    await pumpMadarApp(
      tester,
      deviceLocales: const [Locale('en')],
      initialLocation: AppRoutes.journeyPlan('long'),
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([_long]),
      ],
    );
    await tester.pumpAndSettle();
    expect(find.byKey(const PageStorageKey('journey-surah-1')), findsOneWidget);
    expect(find.byKey(const PageStorageKey('journey-surah-2')), findsOneWidget);
    expect(find.text('0 of 20'), findsNWidgets(2));
    expect(find.byKey(const ValueKey('journey-slot-S001-01')), findsWidgets);
    expect(find.byKey(const ValueKey('journey-slot-S002-01')), findsNothing);
    final second = find.byKey(const PageStorageKey('journey-surah-2'));
    await tester.ensureVisible(second);
    await tester.pumpAndSettle();
    await tester.tap(second);
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('journey-slot-S002-01')), findsOneWidget);
  });

  testWidgets('a short surah folds too, and is named once', (tester) async {
    await pumpMadarApp(
      tester,
      deviceLocales: const [Locale('en')],
      initialLocation: AppRoutes.journeyPlan('surahs'),
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([_surahs]),
      ],
    );
    await tester.pumpAndSettle();
    // The first surah has one session and is being read; the second is long.
    expect(find.byKey(const PageStorageKey('journey-surah-1')), findsOneWidget);
    expect(find.byKey(const PageStorageKey('journey-surah-2')), findsOneWidget);
    expect(find.text('Surah one'), findsNothing);
    expect(find.text('Surah two'), findsNothing);
    expect(find.text('0 of 1'), findsOneWidget);
    expect(find.text('0 of 31'), findsOneWidget);
  });
}
