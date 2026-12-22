import 'dart:convert';
import 'dart:io';
import 'dart:ui' as ui;

import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/auth/google_account.dart';
import 'package:madar_al_huda/core/content/app_settings.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/account/application/account_name.dart';
import 'package:madar_al_huda/features/account/application/account_sync.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/settings/data/settings_repository.dart';
import 'package:madar_al_huda/features/travel/application/travel_mode.dart';
import 'package:madar_al_huda/features/worship/application/current_worship_moment.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:madar_al_huda/features/worship/domain/worship_moment.dart';
import 'package:madar_al_huda/features/worship_log/data/worship_log_store.dart';
import 'package:madar_al_huda/features/worship_log/domain/worship_log.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../helpers/fake_auth.dart';
import '../helpers/memory_sync_server.dart';
import '../helpers/pump_app.dart';

/// Writes PNG pictures of the daily-companion screens for review. Off by
/// default; run with
/// `MADAR_SCREENSHOTS=/some/folder flutter test test/screen/companion_shots_test.dart`.
final _folder = Platform.environment['MADAR_SCREENSHOTS'];

Future<void> _loadFonts() async {
  final manifest =
      jsonDecode(await rootBundle.loadString('FontManifest.json')) as List;
  for (final family in manifest.cast<Map<String, dynamic>>()) {
    final loader = FontLoader(family['family'] as String);
    for (final font in (family['fonts'] as List).cast<Map<String, dynamic>>()) {
      loader.addFont(rootBundle.load(font['asset'] as String));
    }
    await loader.load();
  }
  final sdk = Platform.environment['FLUTTER_ROOT'] ?? '';
  for (final (family, file) in [
    ('MaterialIcons', 'MaterialIcons-Regular.otf'),
    ('Roboto', 'Roboto-Regular.ttf'),
  ]) {
    final path = File('$sdk/bin/cache/artifacts/material_fonts/$file');
    if (!path.existsSync()) continue;
    final bytes = path.readAsBytesSync();
    await (FontLoader(
      family,
    )..addFont(Future.value(ByteData.sublistView(bytes)))).load();
  }
}

Future<void> _save(WidgetTester tester, String name) async {
  final view = tester.binding.renderViews.first;
  final layer = view.debugLayer! as OffsetLayer;
  final image = await tester.runAsync(
    () => layer.toImage(Offset.zero & view.size, pixelRatio: 2),
  );
  final png = await tester.runAsync(
    () => image!.toByteData(format: ui.ImageByteFormat.png),
  );
  image!.dispose();
  File('$_folder/$name.png')
    ..createSync(recursive: true)
    ..writeAsBytesSync(png!.buffer.asUint8List());
}

/// An account whose copy was just brought up to date.
class _Kept extends AccountSyncController {
  @override
  AccountSyncState build() => AccountSyncState(
    user: 'me',
    on: true,
    lastSync: DateTime(2026, 12, 23, 9, 30),
  );

  @override
  Future<void> syncNow() async {}
}

List<Override> _signedIn({required bool kept}) => [
  googleAuthProvider.overrideWithValue(FakeAuth()..returnFromGoogle()),
  syncServerProvider.overrideWithValue(MemorySyncServer()),
  syncShadowProvider.overrideWith((_) => null),
  if (kept) accountSyncProvider.overrideWith(_Kept.new),
];

/// Two weeks of a made-up log.
Future<WorshipLogStore> _sampleLog() async {
  sqfliteFfiInit();
  final store = await WorshipLogStore.open(
    databaseFactoryFfiNoIsolate,
    inMemoryDatabasePath,
  );
  final now = DateTime.now();
  for (var back = 1; back <= 14; back++) {
    final day = DateTime(now.year, now.month, now.day - back);
    for (final (index, slot) in dailyPrayers.indexed) {
      if ((back + index) % 6 == 0) continue;
      await store.put((
        LogKind.prayer,
        WorshipLog.prayerKey(day, slot),
      ), PrayerMark.values[(back + index) % 3].name);
    }
    if (day.weekday == DateTime.monday) {
      await store.put((LogKind.fast, logDay(day)), FastMark.voluntary.name);
    }
  }
  await store.put((LogKind.qada, 'fajr/1'), '12');
  await store.put((LogKind.qada, 'fast/1'), '3');
  return store;
}

void main() {
  setUpAll(() async {
    if (_folder != null) await _loadFonts();
  });

  void shot(
    String name,
    String route, {
    List<Override> overrides = const [],
    double height = 915,
    bool log = false,
    bool named = false,
  }) {
    for (final (tag, language, theme) in [
      ('ar-light', 'ar', 'light'),
      ('en-dark', 'en', 'dark'),
    ]) {
      testWidgets('$name $tag', skip: _folder == null, (tester) async {
        final tracker = log ? await tester.runAsync(_sampleLog) : null;
        await pumpMadarApp(
          tester,
          worshipLog: tracker,
          store: InMemoryKeyValueStore({
            SettingsRepository.themeKey: theme,
            if (named) AccountName.key: 'عبد الله محمود',
            WorshipLocationController.cityKey: ManualCity.dubai.id,
            if (route == AppRoutes.travel) TravelModeController.key: '{"on":true,"home":{"lat":30.04,"lng":31.24,"tz":"Africa/Cairo","cc":"EG","name":"Cairo","ar":"القاهرة"}}',
          }),
          deviceLocales: [Locale(language)],
          initialLocation: route,
          size: Size(412, height),
          additionalOverrides: [
            appSettingsProvider.overrideWithValue(
              AppSettings.fromFeed({
                'app': {
                  'promo': {
                    'custom': [
                      for (var i = 1; i <= 3; i++)
                        {
                          'ar': 'بطاقة تجريبية بعنوان طويل $i',
                          'en': 'A sample card with a longer title $i',
                          'tone': i,
                          'route': 'quran',
                        },
                    ],
                  },
                },
              }, DateTime.now()),
            ),
            ...overrides,
          ],
        );
        if (tracker != null) {
          await tester.runAsync(
            () => Future<void>.delayed(const Duration(milliseconds: 80)),
          );
          await tester.pumpAndSettle();
        }
        await _save(tester, '$name-$tag');
        if (tracker != null) await tester.runAsync(tracker.close);
      });
    }
  }

  shot('home', AppRoutes.home, height: 1500);
  for (final moment in [null, WorshipMoment.evening]) {
    shot(
      'adhkar-${moment?.name ?? 'between'}',
      AppRoutes.adhkar,
      overrides: [currentWorshipMomentProvider.overrideWithValue(moment)],
    );
  }
  shot('after-prayer', AppRoutes.adhkarGroup('after-prayer'));
  shot('prayer', AppRoutes.prayerTimes, height: 1700);
  shot('prayer-month', AppRoutes.prayerMonth, height: 1700);
  shot('tools', AppRoutes.tools, height: 1900);
  shot('travel', AppRoutes.travel, height: 1100);
  shot('fajr-alarm', AppRoutes.fajrAlarm, height: 2300);
  shot('progress', AppRoutes.progress, height: 2300, log: true);
  shot('home-log', AppRoutes.home, height: 1500, log: true);
  shot(
    'account-ask',
    AppRoutes.accountBackup,
    height: 1300,
    overrides: _signedIn(kept: false),
  );
  shot(
    'account-kept',
    AppRoutes.settings,
    height: 2600,
    named: true,
    overrides: _signedIn(kept: true),
  );
  shot(
    'account-invite',
    AppRoutes.progress,
    log: true,
    overrides: _signedIn(kept: false),
  );
  shot('home-named', AppRoutes.home, named: true);
}
