import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/settings/application/app_updates.dart';
import 'package:madar_al_huda/features/settings/presentation/app_update_widgets.dart';
import 'package:material_ui/material_ui.dart';

Map<String, Object?> _feed({
  int minimum = 0,
  String? sha,
  bool required = false,
}) => {
  'version': 1,
  'minimumCode': minimum,
  'release': {
    'code': 80,
    'name': '0.1.0-dev.80',
    'bytes': 4,
    'sha256': ?sha,
    'required': required,
    'notes': {'ar': 'إصلاحات', 'en': 'Fixes'},
  },
};

void main() {
  test('the feed carries the minimum and the release checks', () {
    final sha = sha256.convert([1, 2, 3, 4]).toString();
    final release = PublishedAppUpdate.parse(
      _feed(sha: sha, required: true),
      70,
    )!;
    expect(release.sha256, sha);
    expect(release.bytes, 4);
    expect(release.required, isTrue);
    expect(parseMinimumCode(_feed(minimum: 75)), 75);
    expect(parseMinimumCode({'version': 1, 'release': null}), 0);
    expect(parseMinimumCode({'minimumCode': -3}), 0);
    // Only versions below the minimum are blocked.
    expect(
      const AppUpdateStatus(
        'dev',
        false,
        null,
        false,
        installed: 74,
        minimumCode: 75,
      ).forced,
      isTrue,
    );
    expect(
      const AppUpdateStatus(
        'dev',
        false,
        null,
        false,
        installed: 75,
        minimumCode: 75,
      ).forced,
      isFalse,
    );
    expect(
      const AppUpdateStatus('play', false, null, false, installed: 9).forced,
      isFalse,
    );
  });

  group('download', () {
    late Directory temp;
    setUp(() => temp = Directory.systemTemp.createTempSync('madar-update'));
    tearDown(() => temp.deleteSync(recursive: true));

    AppUpdateInstaller installer(List<int> body) => AppUpdateInstaller(
      client: MockClient((request) async {
        expect(request.url.queryParameters['apk'], 'dev-80');
        return http.Response.bytes(body, 200);
      }),
      directory: () async => temp,
    );

    test('a matching APK is kept for the installer', () async {
      final bytes = [1, 2, 3, 4];
      final release = PublishedAppUpdate.parse(
        _feed(sha: sha256.convert(bytes).toString()),
        70,
      )!;
      final progress = <double?>[];
      final file = await installer(bytes)
          .download('dev', release, progress.add);
      expect(file.path, endsWith('updates/madar-80.apk'));
      expect(await file.readAsBytes(), bytes);
      expect(progress.last, 1);
    });

    test('a corrupted download is refused and removed', () async {
      final release = PublishedAppUpdate.parse(
        _feed(sha: sha256.convert([9, 9, 9, 9]).toString()),
        70,
      )!;
      await expectLater(
        installer([1, 2, 3, 4]).download('dev', release, null),
        throwsStateError,
      );
      expect(Directory('${temp.path}/updates').listSync(), isEmpty);
    });
  });

  group('gate', () {
    Future<InMemoryKeyValueStore> pump(
      WidgetTester tester,
      AppUpdateStatus? status, {
      InMemoryKeyValueStore? store,
    }) async {
      final kv = store ?? InMemoryKeyValueStore();
      await tester.pumpWidget(
        ProviderScope(
          overrides: [keyValueStoreProvider.overrideWithValue(kv)],
          child: MaterialApp(
            home: AppUpdateGate(
              key: UniqueKey(),
              check: () async => status,
              child: const Text('the app'),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();
      return kv;
    }

    final release = PublishedAppUpdate.parse(
      _feed(sha: sha256.convert([1]).toString(), required: true),
      70,
    );

    testWidgets('an old version is blocked until it updates', (tester) async {
      final store = await pump(
        tester,
        AppUpdateStatus(
          'dev',
          false,
          release,
          false,
          installed: 70,
          minimumCode: 80,
        ),
      );
      expect(find.byKey(const Key('forced-update')), findsOneWidget);
      expect(find.text('the app'), findsNothing);
      expect(find.byKey(const Key('app-update-now')), findsOneWidget);
      expect(find.text('0.1.0-dev.80'), findsOneWidget);
      // Offline later: the saved minimum still applies.
      await pump(
        tester,
        const AppUpdateStatus('dev', false, null, true, installed: 70),
        store: store,
      );
      expect(find.byKey(const Key('forced-update')), findsOneWidget);
      expect(find.byKey(const Key('forced-update-retry')), findsOneWidget);
      expect(jsonDecode(store.getString(AppUpdateGate.minimumKey)!), {
        'channel': 'dev',
        'minimum': 80,
      });
    });

    testWidgets('optional updates and unknown platforms never block', (
      tester,
    ) async {
      await pump(
        tester,
        AppUpdateStatus('dev', false, release, false, installed: 70),
      );
      expect(find.text('the app'), findsOneWidget);
      await pump(tester, null);
      expect(find.text('the app'), findsOneWidget);
    });

    testWidgets('the Play build is sent to Play, without an APK', (
      tester,
    ) async {
      await pump(
        tester,
        const AppUpdateStatus(
          'play',
          false,
          null,
          false,
          installed: 5,
          minimumCode: 6,
        ),
      );
      expect(find.byKey(const Key('forced-update')), findsOneWidget);
      expect(find.byKey(const Key('app-update-now')), findsOneWidget);
    });
  });
}
