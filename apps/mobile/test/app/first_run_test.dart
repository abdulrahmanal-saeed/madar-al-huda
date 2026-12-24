import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/first_run.dart';
import 'package:madar_al_huda/app/season_view.dart';
import 'package:madar_al_huda/core/auth/google_account.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/widgets/madar_loader.dart';
import 'package:madar_al_huda/features/reminders/application/reminder_settings_controller.dart';
import 'package:madar_al_huda/features/reminders/data/reminder_scheduler.dart';
import 'package:madar_al_huda/features/reminders/domain/reminder_plan.dart';
import 'package:madar_al_huda/features/reminders/domain/reminder_settings.dart';
import 'package:madar_al_huda/features/reminders/presentation/exact_alarm_prompt.dart';
import 'package:madar_al_huda/features/settings/data/settings_repository.dart';
import 'package:material_ui/material_ui.dart';
import 'package:supabase_flutter/supabase_flutter.dart';

import '../helpers/pump_app.dart';

class _Auth extends Fake implements GoTrueClient {
  final events = StreamController<AuthState>.broadcast();
  static const user = User(
    id: 'first-run-test',
    appMetadata: {},
    userMetadata: {},
    aud: 'authenticated',
    createdAt: '2026-12-10T00:00:00Z',
  );

  @override
  User? currentUser;

  @override
  Stream<AuthState> get onAuthStateChange => events.stream;

  @override
  Future<OAuthResponse> getOAuthSignInUrl({
    required OAuthProvider provider,
    String? redirectTo,
    String? scopes,
    Map<String, String>? queryParams,
  }) async {
    expect(provider, OAuthProvider.google);
    expect(redirectTo, googleAccountCallback);
    return OAuthResponse(
      provider: provider,
      url: 'https://example.test/google-sign-in',
    );
  }

  void finishSignIn() {
    currentUser = user;
    events.add(
      AuthState(
        AuthChangeEvent.signedIn,
        Session(accessToken: 'fixture', tokenType: 'bearer', user: user),
      ),
    );
  }
}

class _Scheduler extends Fake implements ReminderScheduler {
  _Scheduler({this.grants = false});

  /// Whether the user allows notices when Android asks.
  final bool grants;
  int notificationRequests = 0;
  int exactRequests = 0;

  @override
  Future<String?> start(void Function(String) onOpen) async => null;

  @override
  Future<ReminderPermissions> permissions() async => (
    notifications: grants && notificationRequests > 0,
    exactAlarms: exactRequests > 0,
  );

  @override
  Future<bool> requestNotifications() async {
    notificationRequests++;
    return grants;
  }

  @override
  Future<bool> requestExactAlarms() async {
    exactRequests++;
    return true;
  }

  @override
  Future<void> replaceAll(List<PlannedReminder> reminders) async {}
}

void main() {
  testWidgets(
    'first launch: guest, language and theme, location, notifications',
    (tester) async {
      final scheduler = _Scheduler();
      final store = await pumpMadarApp(
        tester,
        initialLocation: AppRoutes.home,
        showStartupSplash: true,
        additionalOverrides: [
          reminderSchedulerProvider.overrideWithValue(scheduler),
        ],
      );
      // The splash first, then the first-run steps.
      await tester.pump(const Duration(seconds: 2));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('first-run-google')), findsNothing);
      expect(find.byKey(const Key('first-run-arabic')), findsNothing);
      await tester.tap(find.byKey(const Key('first-run-guest')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('first-run-arabic')), findsOneWidget);

      await tester.tap(find.byKey(const Key('first-run-arabic')));
      await tester.tap(find.byKey(const Key('first-run-dark')));
      await tester.pumpAndSettle();
      final arabic = lookupAppLocalizations(AppLocales.arabic);
      expect(find.text(arabic.firstRunLookTitle), findsOneWidget);
      expect(store.getString(SettingsRepository.languageKey), 'ar');
      expect(store.getString(SettingsRepository.themeKey), 'dark');

      await tester.tap(find.byKey(const Key('first-run-next')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('first-run-location')), findsOneWidget);
      await tester.tap(find.byKey(const Key('first-run-later')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('first-run-notifications')), findsOneWidget);

      // The balanced set is picked first; the light one keeps the adhan only.
      expect(find.text(arabic.firstRunNotificationsAllow), findsOneWidget);
      bool on(String key) =>
          tester.widget<SwitchListTile>(find.byKey(Key(key))).value;
      expect(on('first-run-adhkar') && on('first-run-wird'), isTrue);
      expect(on('first-run-night'), isFalse);
      await tester.tap(find.byKey(const Key('first-run-preset-light')));
      await tester.pumpAndSettle();
      expect(on('first-run-adhan'), isTrue);
      expect(on('first-run-adhkar') || on('first-run-wird'), isFalse);
      await tester.tap(find.byKey(const Key('first-run-preset-full')));
      await tester.pumpAndSettle();
      expect(
        tester
            .widgetList<SwitchListTile>(find.byType(SwitchListTile))
            .every((tile) => tile.value),
        isTrue,
      );
      expect(scheduler.notificationRequests, 0);

      await tester.tap(find.byKey(const Key('first-run-finish')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('first-run-notifications')), findsNothing);
      expect(scheduler.notificationRequests, 1);
      expect(firstRunDone(store), isTrue);
      final saved = ReminderSettings.decode(
        store.getString(ReminderSettingsController.key),
      );
      expect(saved.adhan && saved.morning && saved.kahf, isTrue);
    },
  );

  testWidgets('allowed reminders then ask for exact alarms, once', (
    tester,
  ) async {
    final scheduler = _Scheduler(grants: true);
    final store = await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.home,
      showStartupSplash: true,
      additionalOverrides: [
        reminderSchedulerProvider.overrideWithValue(scheduler),
      ],
    );
    await tester.pump(const Duration(seconds: 2));
    await tester.pumpAndSettle();
    for (final key in ['guest', 'next', 'later', 'finish']) {
      await tester.tap(find.byKey(Key('first-run-$key')));
      await tester.pumpAndSettle();
    }
    expect(scheduler.notificationRequests, 1);
    expect(find.byKey(const Key('exact-alarm-prompt')), findsOneWidget);
    expect(scheduler.exactRequests, 0);
    await tester.tap(find.byKey(const Key('exact-alarm-allow')));
    await tester.pumpAndSettle();
    expect(scheduler.exactRequests, 1);
    expect(find.byKey(const Key('exact-alarm-prompt')), findsNothing);
    expect(store.getBool(exactAlarmAskedKey), isTrue);
  });

  for (final asked in [false, true]) {
    testWidgets(
      'an updated app asks for exact alarms unless it did (asked: $asked)',
      (tester) async {
        final scheduler = _Scheduler(grants: true)..notificationRequests = 1;
        await pumpMadarApp(
          tester,
          initialLocation: AppRoutes.home,
          showStartupSplash: true,
          store: InMemoryKeyValueStore({
            firstRunDoneKey: true,
            exactAlarmAskedKey: asked,
            ReminderSettingsController.key: const ReminderSettings()
                .copyWith(adhan: true)
                .encode(),
          }),
          additionalOverrides: [
            reminderSchedulerProvider.overrideWithValue(scheduler),
          ],
        );
        await tester.pump(const Duration(seconds: 2));
        await tester.pumpAndSettle();
        expect(
          find.byKey(const Key('exact-alarm-prompt')),
          asked ? findsNothing : findsOneWidget,
        );
      },
    );
  }

  testWidgets('skipping reminders asks for nothing and turns none on', (
    tester,
  ) async {
    final scheduler = _Scheduler();
    final store = await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.home,
      showStartupSplash: true,
      additionalOverrides: [
        reminderSchedulerProvider.overrideWithValue(scheduler),
      ],
    );
    await tester.pump(const Duration(seconds: 2));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('first-run-guest')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('first-run-next')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('first-run-later')));
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('first-run-skip')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('first-run-notifications')), findsNothing);
    expect(scheduler.notificationRequests, 0);
    expect(firstRunDone(store), isTrue);
    final saved = ReminderSettings.decode(
      store.getString(ReminderSettingsController.key),
    );
    expect(saved.adhan || saved.morning || saved.wird, isFalse);
  });

  testWidgets('Google starts in the browser and proceeds after the session', (
    tester,
  ) async {
    final auth = _Auth();
    addTearDown(auth.events.close);
    const launcher = MethodChannel('plugins.flutter.io/url_launcher');
    final messenger =
        TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    final calls = <MethodCall>[];
    messenger.setMockMethodCallHandler(launcher, (call) async {
      calls.add(call);
      return calls.length > 1;
    });
    addTearDown(() => messenger.setMockMethodCallHandler(launcher, null));
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.home,
      showStartupSplash: true,
      deviceLocales: const [Locale('ar')],
      additionalOverrides: [googleAuthProvider.overrideWithValue(auth)],
    );
    final google = find.byKey(const Key('first-run-google'));
    final guest = find.byKey(const Key('first-run-guest'));
    expect(google.hitTestable(), findsNothing);
    await tester.pump(const Duration(seconds: 2));
    await tester.pumpAndSettle();

    final arabic = lookupAppLocalizations(AppLocales.arabic);
    expect(find.text(arabic.firstRunAccountTitle), findsOneWidget);
    expect(find.text(arabic.firstRunContinueAsGuest), findsOneWidget);
    expect(find.text(arabic.settingsGuestModeBody), findsNothing);
    expect(Directionality.of(tester.element(guest)), TextDirection.rtl);
    await tester.tap(google);
    await tester.pumpAndSettle();
    expect(find.text(arabic.settingsGoogleSignInError), findsOneWidget);

    await tester.tap(google);
    await tester.pumpAndSettle();
    expect(calls, hasLength(2));
    expect(calls.last.method, 'launch');
    expect(
      calls.last.arguments,
      containsPair('url', 'https://example.test/google-sign-in'),
    );
    expect(find.text(arabic.firstRunGoogleOpened), findsOneWidget);
    expect(guest.hitTestable(), findsOneWidget);
    expect(google.hitTestable(), findsOneWidget);
    expect(find.byKey(const Key('first-run-arabic')), findsNothing);

    auth.events.addError(const AuthException('Callback failed'));
    await tester.pumpAndSettle();
    expect(find.text(arabic.settingsGoogleSignInError), findsOneWidget);
    await tester.tap(google);
    await tester.pumpAndSettle();
    auth.finishSignIn();
    await tester.pumpAndSettle();
    expect(google, findsNothing);
    expect(find.byKey(const Key('first-run-arabic')), findsOneWidget);
  });

  testWidgets('an existing session resumes setup at language and theme', (
    tester,
  ) async {
    final auth = _Auth()..currentUser = _Auth.user;
    addTearDown(auth.events.close);
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.home,
      showStartupSplash: true,
      additionalOverrides: [googleAuthProvider.overrideWithValue(auth)],
    );
    await tester.pump(const Duration(seconds: 2));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('first-run-account')), findsNothing);
    expect(find.byKey(const Key('first-run-arabic')), findsOneWidget);
  });

  for (final reduceMotion in [false, true]) {
    testWidgets(
      'welcome logo keeps its orbit with reduce motion $reduceMotion',
      (tester) async {
        await pumpMadarApp(
          tester,
          initialLocation: AppRoutes.home,
          showStartupSplash: true,
          store: InMemoryKeyValueStore({
            SettingsRepository.reduceMotionKey: reduceMotion,
          }),
        );
        final orbit = find.byKey(const Key('first-run-orbit'));
        final emblem = find.descendant(
          of: find.byKey(const Key('first-run-account')),
          matching: find.image(const AssetImage(MadarLoader.emblemAsset)),
        );
        double rotation() =>
            tester.widget<Transform>(orbit).transform.entry(0, 1);
        final emblemPosition = tester.getCenter(emblem);
        expect(
          find.descendant(
            of: orbit,
            matching: find.image(const AssetImage(MadarLoader.orbitAsset)),
          ),
          findsOneWidget,
        );

        await tester.pump(const Duration(seconds: 1));
        expect(rotation(), 0);
        await tester.tap(find.byKey(const ValueKey('approved-startup-splash')));
        await tester.pump();
        await tester.pump(const Duration(seconds: 1));
        expect(rotation().abs(), reduceMotion ? 0 : greaterThan(.1));
        expect(tester.getCenter(emblem), emblemPosition);

        await tester.pumpAndSettle();
        expect(rotation(), closeTo(0, 1e-8));
      },
    );
  }

  testWidgets('returning users go straight to the app', (tester) async {
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.home,
      showStartupSplash: true,
      store: InMemoryKeyValueStore({firstRunDoneKey: true}),
    );
    await tester.pump(const Duration(seconds: 2));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('first-run-account')), findsNothing);
    expect(find.byKey(const Key('first-run-arabic')), findsNothing);
  });

  for (final (address, asked) in [
    ('https://x.test/?m3_preview=${'a' * 48}', false),
    ('https://x.test/?m3_open=library', true),
  ]) {
    testWidgets('a private preview shows the design at once (asked: $asked)', (
      tester,
    ) async {
      final store = await pumpMadarApp(
        tester,
        initialLocation: AppRoutes.home,
        showStartupSplash: true,
        additionalOverrides: [
          previewAddressProvider.overrideWithValue(Uri.parse(address)),
        ],
      );
      await tester.pump(const Duration(seconds: 2));
      await tester.pumpAndSettle();
      expect(
        find.byKey(const Key('first-run-guest')),
        asked ? findsOneWidget : findsNothing,
      );
      expect(firstRunDone(store), isFalse, reason: 'a real visit still asks');
    });
  }
}
