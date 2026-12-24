import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/season_look_sync.dart';
import 'package:madar_al_huda/app/season_view.dart';
import 'package:madar_al_huda/core/config/m3_campaign.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_stub.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/config/season_look.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/prayer/application/prayer_widget_sync.dart';
import 'package:madar_al_huda/features/settings/application/settings_controller.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_test_fixture.dart';

/// The launcher icon and widget look of a season (M7-07): the owner names a
/// drawing, this device works out its days and applies them offline.
Map<String, Object?> campaign(
  String id,
  String from,
  String to, {
  int priority = 20,
}) => {
  'id': id,
  'name': {'ar': 'موسم', 'en': 'Season'},
  'template': 'custom',
  'look': 'regular',
  'priority': priority,
  'window': {'type': 'dates', 'from': from, 'to': to},
  'artwork': {for (final slot in m3CampaignSlots) slot: null},
  'greeting': {'ar': '', 'en': ''},
  'banners': const <Object?>[],
  'layout': null,
  'colors': null,
};

Map<String, Object?> look(String id, String icon, [String? widgets]) => {
  'campaign': id,
  'icon': icon,
  'widgets': widgets ?? icon,
};

int get _now => DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000;

String envelope(
  List<Object?> campaigns,
  List<Object?>? looks, {
  int generation = 1,
}) => jsonEncode(
  m3TestEnvelope(
    generation: generation,
    issuedAt: _now,
    campaigns: campaigns,
    looks: looks,
  ),
);

M3RuntimeConfig runtime(List<Object?> campaigns, List<Object?>? looks) =>
    M3EnvelopeVerifier.verifyJson(
      envelope(campaigns, looks),
      keys: m3TestRegistry,
      context: m3TestClient,
      maxGeneration: 0,
    ).config;

final class _Phone implements SeasonLookTarget {
  final plans = <List<SeasonLookRun>>[];
  bool fails = false;

  @override
  Future<void> plan(List<SeasonLookRun> runs) async {
    if (fails) throw StateError('no launcher');
    plans.add(runs);
  }
}

void main() {
  final ramadan = campaign('ramadan-1', '2027-02-08', '2027-03-08');
  final eid = campaign('eid-1', '2027-03-09', '2027-03-11');
  const today = '2027-01-01';

  test('the days of each look, one after the other', () {
    final config = runtime(
      [ramadan, eid],
      [look('ramadan-1', 'ramadan'), look('eid-1', 'eid', 'original')],
    );
    expect(seasonLookRuns(config, DateTime.parse(today)), [
      (
        from: '2027-02-08',
        to: '2027-03-08',
        icon: 'ramadan',
        widgets: 'ramadan',
      ),
      (from: '2027-03-09', to: '2027-03-11', icon: 'eid', widgets: 'original'),
    ]);
    // From inside the season, and once it is over.
    expect(seasonLookRuns(config, DateTime(2027, 3, 8)).first, (
      from: '2027-03-08',
      to: '2027-03-08',
      icon: 'ramadan',
      widgets: 'ramadan',
    ));
    expect(seasonLookRuns(config, DateTime(2027, 3, 12)), isEmpty);
  });

  test('a day belongs to one campaign: the one its pictures come from', () {
    final over = campaign('over-1', '2027-02-10', '2027-02-11', priority: 30);
    expect(
      [
        for (final run in seasonLookRuns(
          runtime([ramadan, over], [look('ramadan-1', 'ramadan')]),
          DateTime.parse(today),
        ))
          (run.from, run.to),
      ],
      [('2027-02-08', '2027-02-09'), ('2027-02-12', '2027-03-08')],
    );
  });

  test('a drawing this build does not have stays the original', () {
    final config = runtime(
      [ramadan, eid],
      [look('ramadan-1', 'spring', 'ramadan'), look('eid-1', 'spring')],
    );
    expect(config.looks['ramadan-1'], (icon: 'original', widgets: 'ramadan'));
    final runs = seasonLookRuns(config, DateTime.parse(today));
    expect(runs.single.icon, 'original');
    expect(runs.single.to, '2027-03-08', reason: 'nothing left of the other');
  });

  test('a release of before M7 asks for nothing', () {
    expect(runtime([ramadan], null).looks, isEmpty);
    expect(
      seasonLookRuns(runtime([ramadan], null), DateTime.parse(today)),
      isEmpty,
    );
  });

  test('a list that is not the agreed shape refuses the release', () {
    for (final (name, looks) in <(String, List<Object?>)>[
      ('twice', [look('ramadan-1', 'eid'), look('ramadan-1', 'hajj')]),
      (
        'an extra field',
        [
          {...look('ramadan-1', 'eid'), 'url': 'https://example.com/icon.png'},
        ],
      ),
      (
        'a missing field',
        [
          {'campaign': 'ramadan-1', 'icon': 'eid'},
        ],
      ),
      ('not an object', ['ramadan']),
      ('too many', [for (var i = 0; i < 9; i++) look('ramadan-$i', 'eid')]),
    ]) {
      expect(
        () => runtime([ramadan], looks),
        throwsFormatException,
        reason: name,
      );
    }
  });

  group('what the phone is told', () {
    late InMemoryKeyValueStore store;
    late MemoryM3ConfigCache cache;
    late _Phone phone;
    late List<String> answers;

    setUp(() {
      store = InMemoryKeyValueStore();
      cache = MemoryM3ConfigCache();
      phone = _Phone();
      answers = [];
    });

    ProviderContainer device() {
      final container = ProviderContainer(
        overrides: [
          keyValueStoreProvider.overrideWithValue(store),
          m3ConfigCacheProvider.overrideWithValue(cache),
          m3PinnedKeysProvider.overrideWithValue(m3TestRegistry),
          m3ClientContextProvider.overrideWithValue(m3TestClient),
          localDayProvider.overrideWithValue(DateTime.parse(today)),
          seasonLookTargetProvider.overrideWithValue(phone),
          m3ConfigFetcherProvider.overrideWithValue(
            (_, _) async => answers.isEmpty
                ? const M3FetchResponse(status: 0)
                : M3FetchResponse(status: 200, body: answers.removeAt(0)),
          ),
        ],
      );
      addTearDown(container.dispose);
      return container;
    }

    Future<void> show(WidgetTester tester, ProviderContainer container) =>
        tester.pumpWidget(
          UncontrolledProviderScope(
            container: container,
            child: const SeasonLookSync(child: SizedBox()),
          ),
        );

    testWidgets('nothing before a published configuration was read', (
      tester,
    ) async {
      final container = device();
      await show(tester, container);
      await tester.pumpAndSettle();
      expect(phone.plans, isEmpty, reason: 'it keeps what it was told before');

      answers = [
        envelope([ramadan], [look('ramadan-1', 'ramadan')]),
      ];
      await container.read(m3ConfigControllerProvider.notifier).refresh();
      await tester.pumpAndSettle();
      expect(phone.plans.single.single.icon, 'ramadan');

      // The same again is not sent again.
      await tester.pumpAndSettle();
      await show(tester, container);
      expect(phone.plans, hasLength(1));

      // The owner stops the campaign.
      answers = [envelope(const [], null, generation: 2)];
      await container.read(m3ConfigControllerProvider.notifier).refresh();
      await tester.pumpAndSettle();
      expect(phone.plans.last, isEmpty);
    });

    testWidgets('a start without a connection uses the saved one', (
      tester,
    ) async {
      answers = [
        envelope([ramadan], [look('ramadan-1', 'ramadan')]),
      ];
      await device().read(m3ConfigControllerProvider.notifier).refresh();
      await show(tester, device());
      await tester.pumpAndSettle();
      expect(phone.plans.single.single.from, '2027-02-08');
    });

    testWidgets('a reader without seasonal decorations keeps the original', (
      tester,
    ) async {
      answers = [
        envelope([ramadan], [look('ramadan-1', 'ramadan')]),
      ];
      final container = device();
      await container.read(m3ConfigControllerProvider.notifier).refresh();
      await show(tester, container);
      await container
          .read(settingsControllerProvider.notifier)
          .setSeasonalDecorations(enabled: false);
      await tester.pumpAndSettle();
      expect(phone.plans, hasLength(2));
      expect(phone.plans.last, isEmpty);
    });

    testWidgets('a launcher that refuses never stops the app', (tester) async {
      phone.fails = true;
      answers = [
        envelope([ramadan], [look('ramadan-1', 'ramadan')]),
      ];
      final container = device();
      await container.read(m3ConfigControllerProvider.notifier).refresh();
      await show(tester, container);
      await tester.pumpAndSettle();
      expect(tester.takeException(), isA<StateError>());
      expect(find.byType(SizedBox), findsOneWidget);
    });
  });

  test('a widget style is chosen only once the reader picks one', () async {
    final store = InMemoryKeyValueStore();
    final container = ProviderContainer(
      overrides: [keyValueStoreProvider.overrideWithValue(store)],
    );
    addTearDown(container.dispose);
    var told = 0;
    container.listen(widgetStyleProvider, (_, _) => told++);
    final setting = container.read(widgetStyleProvider.notifier);
    expect(setting.chosen, isFalse);
    // The same as the app starts with, but picked.
    await setting.select(WidgetStyle.violet);
    expect(setting.chosen, isTrue);
    await container.pump();
    expect(told, 1, reason: 'the widgets hear of it');
  });

  group('the Android files', () {
    String file(String path) =>
        File('android/app/src/$path').readAsStringSync();
    final aliases = RegExp(
      r'<activity-alias\s+android:name="([^"]+)"([^>]*?)(/>|>(.*?)</activity-alias>)',
      dotAll: true,
    );

    test('one launcher entry is on, under the name phones already know', () {
      final manifest = file('main/AndroidManifest.xml');
      final entries = {
        for (final m in aliases.allMatches(manifest)) m[1]!: '${m[2]}${m[4]}',
      };
      expect(entries.keys, [
        '.MainActivity',
        '.IconRamadan',
        '.IconEid',
        '.IconHajj',
      ]);
      for (final MapEntry(key: name, value: text) in entries.entries) {
        expect(text, contains('android:targetActivity=".MadarActivity"'));
        expect(text, contains('android:exported="true"'));
        expect(text, contains('android.intent.category.LAUNCHER'));
        expect(
          text,
          contains('android:enabled="${name == '.MainActivity'}"'),
          reason: name,
        );
        // Links go to the activity itself, whatever icon is on.
        expect(text, isNot(contains('android.intent.action.VIEW')));
      }
      final activity = manifest.substring(
        manifest.indexOf('android:name=".MadarActivity"'),
        manifest.indexOf('</activity>'),
      );
      expect(activity, isNot(contains('category.LAUNCHER')));
      expect(activity, contains('android.intent.action.VIEW'));
    });

    test('the private lesson reader takes none of them', () {
      final pilot = file('pilot/AndroidManifest.xml');
      for (final m in aliases.allMatches(file('main/AndroidManifest.xml'))) {
        expect(
          RegExp(
            '<activity-alias android:name="${RegExp.escape(m[1]!)}"[^>]*tools:node="remove"',
          ).hasMatch(pilot),
          isTrue,
          reason: m[1],
        );
      }
      expect(pilot, contains('android:name=".MadarActivity"'));
    });

    test('nothing of the app opens through the launcher entry', () {
      final kotlin = Directory(
        'android/app/src/main/kotlin/com/abdulrahmanalsaeed/madaralhuda',
      ).listSync().whereType<File>();
      for (final source in kotlin) {
        final text = source.readAsStringSync();
        expect(text, isNot(contains('MainActivity::class')));
        expect(text, isNot(contains('getLaunchIntentForPackage')));
      }
    });

    test('every look has its drawings, and both sides know the same names', () {
      final rules = file(
        'main/kotlin/com/abdulrahmanalsaeed/madaralhuda/SeasonLookRules.kt',
      );
      expect(rules, contains('listOf(ORIGINAL, "ramadan", "eid", "hajj")'));
      for (final name in seasonLookNames.difference({originalLook})) {
        for (final path in [
          'mipmap-anydpi-v26/ic_launcher_$name.xml',
          for (final d in ['mdpi', 'hdpi', 'xhdpi', 'xxhdpi', 'xxxhdpi'])
            'mipmap-$d/ic_launcher_$name.png',
          'drawable/widget_bg_$name.xml',
          'drawable/widget_art_$name.xml',
        ]) {
          expect(
            File('android/app/src/main/res/$path').existsSync(),
            isTrue,
            reason: path,
          );
        }
      }
    });
  });
}
