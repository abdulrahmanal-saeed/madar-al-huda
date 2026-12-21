import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/auth/google_account.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:madar_al_huda/features/prayer/presentation/prayer_times_screen.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:madar_al_huda/features/worship/presentation/worship_hub_screen.dart';
import 'package:material_ui/material_ui.dart';
import 'package:supabase_flutter/supabase_flutter.dart';

import '../helpers/pump_app.dart';

class _AcademyAuth extends Fake implements GoTrueClient {
  final events = StreamController<AuthState>.broadcast();

  @override
  User? currentUser;

  @override
  Stream<AuthState> get onAuthStateChange => events.stream;

  void emitUser(User? user) {
    currentUser = user;
    events.add(
      user == null
          ? const AuthState(AuthChangeEvent.signedOut, null)
          : AuthState(
              AuthChangeEvent.signedIn,
              Session(accessToken: 'fixture', tokenType: 'bearer', user: user),
            ),
    );
  }
}

const _signedIn = User(
  id: 'academy-test',
  appMetadata: {},
  userMetadata: {},
  aud: 'authenticated',
  createdAt: '2026-12-10T00:00:00Z',
);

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

  testWidgets(
    'quick access wraps responsively beneath the prayer card without hiding primary actions',
    (tester) async {
      await pumpMadarApp(
        tester,
        managedLibrary: {
          'app': {
            'promo': {'enabled': false},
          },
          'appearance': {
            'sections': [
              {
                'id': 's-01a2e7096093',
                'kind': 'links',
                'title': {'ar': 'قصص الصحابة', 'en': 'Companion stories'},
                'items': [
                  {
                    'title': {
                      'ar': 'سلسلة تجريبية',
                      'en': 'Companion series fixture',
                    },
                    'url': 'https://example.com/companion-fixture',
                  },
                ],
              },
            ],
          },
        },
      );
      final shortcuts = find.byKey(const ValueKey('home-quick-access'));
      final prayer = find.byKey(const Key('prayer-setup-hero'));
      expect(
        tester.getTopLeft(shortcuts).dy,
        greaterThan(tester.getBottomLeft(prayer).dy),
      );
      expect(tester.widget(shortcuts), isA<Wrap>());
      expect(find.text(l10n.homeContinueTitle), findsNothing);
      for (final key in const [
        ValueKey('quick-access-reading'),
        ValueKey('quick-access-AppSection.qibla'),
        ValueKey('home-radio'),
        ValueKey('quick-access-academy'),
      ]) {
        final tile = find.byKey(key);
        expect(tile, findsOneWidget);
        final rect = tester.getRect(tile);
        expect(rect.left, greaterThanOrEqualTo(0));
        expect(rect.right, lessThanOrEqualTo(tester.view.physicalSize.width));
        expect(rect.width, greaterThanOrEqualTo(48));
        expect(rect.height, greaterThanOrEqualTo(48));
      }
      final companions = find.descendant(
        of: shortcuts,
        matching: find.text('Companion stories'),
      );
      expect(companions, findsOneWidget);
      await tester.ensureVisible(companions);
      await tester.pumpAndSettle();
      await tester.tap(companions);
      await tester.pumpAndSettle();
      expect(find.text('Companion series fixture'), findsOneWidget);
    },
  );

  group('Academy account note', () {
    final academyOn = {
      'app': {
        'features': {'academy': true},
      },
    };
    final note = find.byKey(const ValueKey('academy-account-prompt'));

    testWidgets('appears for guests and follows sign-in and sign-out', (
      tester,
    ) async {
      final client = _AcademyAuth();
      addTearDown(client.events.close);
      await pumpMadarApp(
        tester,
        store: InMemoryKeyValueStore({'academy.accountPromptSeen': true}),
        initialLocation: AppRoutes.academy,
        managedLibrary: academyOn,
        additionalOverrides: [googleAuthProvider.overrideWithValue(client)],
      );
      await tester.pumpAndSettle();
      expect(note, findsOneWidget);
      expect(find.text(l10n.academyAccountPromptBody), findsOneWidget);
      client.emitUser(_signedIn);
      await tester.pumpAndSettle();
      expect(note, findsNothing);
      client.emitUser(null);
      await tester.pumpAndSettle();
      expect(note, findsOneWidget);
    });

    testWidgets('does not flash while a restored session is active', (
      tester,
    ) async {
      final client = _AcademyAuth()..currentUser = _signedIn;
      addTearDown(client.events.close);
      await pumpMadarApp(
        tester,
        initialLocation: AppRoutes.academy,
        managedLibrary: academyOn,
        additionalOverrides: [googleAuthProvider.overrideWithValue(client)],
      );
      await tester.pumpAndSettle();
      expect(note, findsNothing);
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
