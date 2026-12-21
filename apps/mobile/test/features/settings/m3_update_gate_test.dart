import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/settings/application/app_updates.dart';
import 'package:madar_al_huda/features/settings/presentation/app_update_widgets.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/config/m3_test_fixture.dart';

M3RuntimeConfig _runtime({required Map<String, Object?> policy}) =>
    M3RuntimeConfig.fromPayload(
      m3TestPayload(updatePolicy: policy),
      now: DateTime.now().toUtc(),
    );

Future<void> _pumpGate(
  WidgetTester tester, {
  required M3RuntimeConfig runtime,
  required Future<AppUpdateStatus?> Function() check,
  InMemoryKeyValueStore? store,
}) async {
  await tester.pumpWidget(
    ProviderScope(
      key: UniqueKey(),
      overrides: [
        keyValueStoreProvider.overrideWithValue(
          store ?? InMemoryKeyValueStore(),
        ),
        m3RuntimeOverrideProvider.overrideWithValue(runtime),
        m3ClientContextProvider.overrideWithValue(m3TestClient),
      ],
      child: MaterialApp(
        home: AppUpdateGate(check: check, child: const Text('local content')),
      ),
    ),
  );
}

void main() {
  final nowSeconds = DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000;

  testWidgets(
    'Play M3 floor blocks online and fails open offline after grace',
    (tester) async {
      final runtime = _runtime(
        policy: m3TestUpdatePolicy(min: 5, graceHours: 24),
      );
      await _pumpGate(
        tester,
        runtime: runtime,
        check: () async => const AppUpdateStatus(
          'play',
          false,
          null,
          false,
          installed: 3,
          minimumCode: 0,
        ),
      );
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('forced-update')), findsOneWidget);
      expect(find.text('local content'), findsNothing);

      // Offline (including beyond the grace window in this fresh session)
      // never blocks local content; policy applies only to online Play flows.
      await _pumpGate(
        tester,
        runtime: runtime,
        check: () async => const AppUpdateStatus(
          'play',
          false,
          null,
          true,
          installed: 3,
          minimumCode: 99,
        ),
      );
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('forced-update')), findsNothing);
      expect(find.text('local content'), findsOneWidget);
    },
  );

  testWidgets(
    'expired M3 policy fails open and ignores stale legacy Play minimum',
    (tester) async {
      final runtime = _runtime(
        policy: m3TestUpdatePolicy(
          min: 5,
          recommended: 7,
          expiresAt: nowSeconds - 60,
        ),
      );
      await _pumpGate(
        tester,
        runtime: runtime,
        check: () async => const AppUpdateStatus(
          'play',
          false,
          null,
          false,
          installed: 3,
          minimumCode: 99,
        ),
      );
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('forced-update')), findsNothing);
      expect(find.text('local content'), findsOneWidget);
    },
  );

  testWidgets(
    'unconfigured M3 policy keeps legacy Play online minimum but does not block offline',
    (tester) async {
      final runtime = _runtime(policy: m3TestUpdatePolicy());
      await _pumpGate(
        tester,
        runtime: runtime,
        check: () async => const AppUpdateStatus(
          'play',
          false,
          null,
          false,
          installed: 5,
          minimumCode: 6,
        ),
      );
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('forced-update')), findsOneWidget);

      await _pumpGate(
        tester,
        runtime: runtime,
        check: () async => const AppUpdateStatus(
          'play',
          false,
          null,
          true,
          installed: 5,
          minimumCode: 6,
        ),
      );
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('forced-update')), findsNothing);
      expect(find.text('local content'), findsOneWidget);
    },
  );

  testWidgets(
    'Dev and Preview keep legacy feed minimum online and saved offline',
    (tester) async {
      final runtime = _runtime(
        policy: m3TestUpdatePolicy(min: 50, graceHours: 1),
      );
      for (final channel in const ['dev', 'preview']) {
        await _pumpGate(
          tester,
          runtime: runtime,
          check: () async => AppUpdateStatus(
            channel,
            false,
            null,
            false,
            installed: 10,
            minimumCode: 11,
          ),
        );
        await tester.pumpAndSettle();
        expect(
          find.byKey(const Key('forced-update')),
          findsOneWidget,
          reason: channel,
        );
      }
      // Saved minimum still applies to an unreachable Dev feed.
      final store = InMemoryKeyValueStore({
        AppUpdateGate.minimumKey: '{"channel":"dev","minimum":11}',
      });
      await _pumpGate(
        tester,
        runtime: runtime,
        check: () async =>
            const AppUpdateStatus('dev', false, null, true, installed: 10),
        store: store,
      );
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('forced-update')), findsOneWidget);
    },
  );

  for (final mode in ['null', 'throw', 'timeout']) {
    testWidgets('R03 unknown Play check preserves local content $mode', (
      tester,
    ) async {
      final runtime = _runtime(
        policy: m3TestUpdatePolicy(min: 5, graceHours: 24),
      );
      await _pumpGate(
        tester,
        runtime: runtime,
        check: () async {
          if (mode == 'throw') throw StateError('service unavailable');
          if (mode == 'timeout') return Completer<AppUpdateStatus?>().future;
          return null;
        },
      );
      await tester.pump(const Duration(seconds: 30));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('forced-update')), findsNothing);
      expect(find.text('local content'), findsOneWidget);
    });
  }
  testWidgets(
    'late network result re-evaluates without a stale permanent block',
    (tester) async {
      final runtime = _runtime(
        policy: m3TestUpdatePolicy(min: 5, graceHours: 24),
      );
      final pending = Completer<AppUpdateStatus?>();
      await _pumpGate(tester, runtime: runtime, check: () => pending.future);
      await tester.pump();
      // Pending is unknown: do not block the local reader waiting for the network.
      expect(find.byKey(const Key('forced-update')), findsNothing);
      expect(find.text('local content'), findsOneWidget);
      pending.complete(
        const AppUpdateStatus(
          'play',
          false,
          null,
          true,
          installed: 3,
          minimumCode: 99,
        ),
      );
      await tester.pumpAndSettle();
      // The late offline answer re-evaluates the gate; neither M3 offline grace
      // nor a stale legacy minimum leaves a permanent block.
      expect(find.byKey(const Key('forced-update')), findsNothing);
      expect(find.text('local content'), findsOneWidget);
    },
  );
}
