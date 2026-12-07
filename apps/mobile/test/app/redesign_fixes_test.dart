import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/auth/google_account.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_account_prompt.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:madar_al_huda/features/prayer/presentation/prayer_times_screen.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:madar_al_huda/features/worship/presentation/worship_hub_screen.dart';
import 'package:material_ui/material_ui.dart';
import 'package:supabase_flutter/supabase_flutter.dart';

import '../helpers/pump_app.dart';

void main() {
  final l10n = lookupAppLocalizations(const Locale('en'));

  testWidgets('Back from prayer times opened on Home returns to Home', (
    tester,
  ) async {
    await pumpMadarApp(tester);
    await tester.tap(find.byKey(const Key('prayer-setup-hero')));
    await tester.pumpAndSettle();
    expect(find.byType(PrayerTimesScreen), findsOneWidget);

    await tester.tap(find.byType(BackButton));
    await tester.pumpAndSettle();
    expect(find.byType(HomeScreen), findsOneWidget);
    expect(find.byType(WorshipHubScreen), findsNothing);
  });

  testWidgets('the Home prayer card lists sunrise with the five prayers', (
    tester,
  ) async {
    await pumpMadarApp(
      tester,
      store: InMemoryKeyValueStore({
        WorshipLocationController.cityKey: 'cairo-eg',
      }),
    );
    for (final slot in ['fajr', 'sunrise', 'dhuhr', 'asr', 'maghrib', 'isha']) {
      expect(find.byKey(ValueKey('hero-prayer-$slot')), findsOneWidget);
    }
  });

  group('Academy account note', () {
    final academyOn = {
      'app': {
        'features': {'academy': true},
      },
    };
    GoTrueClient auth() =>
        GoTrueClient(url: 'http://localhost:1', autoRefreshToken: false);

    testWidgets('appears once, and says progress is not saved to an account', (
      tester,
    ) async {
      final store = InMemoryKeyValueStore();
      final client = auth();
      await pumpMadarApp(
        tester,
        store: store,
        initialLocation: AppRoutes.academy,
        managedLibrary: academyOn,
        additionalOverrides: [googleAuthProvider.overrideWithValue(client)],
      );
      await tester.pumpAndSettle();
      expect(
        find.byKey(const ValueKey('academy-account-prompt')),
        findsOneWidget,
      );
      expect(find.text(l10n.academyAccountPromptBody), findsOneWidget);
      expect(l10n.academyAccountPromptBody, contains('not available yet'));
      expect(store.getBool(academyAccountPromptSeenKey), isTrue);

      await tester.tap(find.text(l10n.academyAccountPromptLater));
      await tester.pumpAndSettle();
      expect(
        find.byKey(const ValueKey('academy-account-prompt')),
        findsNothing,
      );
    });

    testWidgets('is not shown again once seen', (tester) async {
      await pumpMadarApp(
        tester,
        store: InMemoryKeyValueStore({academyAccountPromptSeenKey: true}),
        initialLocation: AppRoutes.academy,
        managedLibrary: academyOn,
        additionalOverrides: [googleAuthProvider.overrideWithValue(auth())],
      );
      await tester.pumpAndSettle();
      expect(
        find.byKey(const ValueKey('academy-account-prompt')),
        findsNothing,
      );
    });

    testWidgets('is not shown where Google sign-in is unavailable', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        initialLocation: AppRoutes.academy,
        managedLibrary: academyOn,
      );
      await tester.pumpAndSettle();
      expect(
        find.byKey(const ValueKey('academy-account-prompt')),
        findsNothing,
      );
    });
  });
}
