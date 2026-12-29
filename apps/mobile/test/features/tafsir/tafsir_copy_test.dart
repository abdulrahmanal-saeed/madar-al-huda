import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/tafsir/application/tafsir_providers.dart';
import 'package:madar_al_huda/features/tafsir/data/tafsir_repository.dart';
import 'package:madar_al_huda/features/tafsir/domain/tafsir_models.dart';
import 'package:madar_al_huda/features/tafsir/presentation/tafsir_reader.dart';
import 'package:material_ui/material_ui.dart';

import 'fixtures.dart';

/// A book that cannot be read until [passage] is there.
class _Engine extends Fake implements TafsirEngine {
  TafsirEntry? passage;

  @override
  Future<TafsirEntry?> entry(String bookId, TafsirAyah ayah) async =>
      passage ?? (throw const TafsirException('the book cannot be opened now'));
}

const _passage = TafsirEntry(
  bookId: 'test-tafsir',
  ayah: '1:2',
  group: '1:2',
  from: '1:2',
  to: '1:2',
  ayahs: ['1:2'],
  text: '<p>placeholder</p>',
  language: 'ar',
  direction: 'rtl',
  version: '1.0.0',
);

void main() {
  late _Engine engine;
  late List<Object?> copied;

  Future<void> show(WidgetTester tester, Widget child) => tester.pumpWidget(
    ProviderScope(
      overrides: [
        keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore()),
        tafsirManifestProvider.overrideWith((_) => manifestWith([book()])),
        tafsirInstalledProvider.overrideWith((_) => const []),
        tafsirEngineProvider.overrideWith((_) => engine),
      ],
      child: MaterialApp(
        localizationsDelegates: AppLocalizations.localizationsDelegates,
        supportedLocales: AppLocalizations.supportedLocales,
        locale: const Locale('en'),
        home: Scaffold(body: child),
      ),
    ),
  );

  Future<void> open(WidgetTester tester) async {
    engine = _Engine();
    copied = [];
    final messenger = tester.binding.defaultBinaryMessenger;
    messenger.setMockMethodCallHandler(SystemChannels.platform, (call) async {
      if (call.method == 'Clipboard.setData') {
        copied.add((call.arguments as Map)['text']);
      }
      return null;
    });
    addTearDown(
      () => messenger.setMockMethodCallHandler(SystemChannels.platform, null),
    );
    await show(tester, const TafsirReader(surah: 1, ayah: 2, language: 'en'));
    await tester.pump();
    await tester.pump();
  }

  testWidgets('copying a verse that does not load, then leaving, is not an '
      'error', (tester) async {
    await open(tester);
    await tester.tap(find.byIcon(Icons.copy_outlined));
    await tester.pump();

    await show(tester, const SizedBox());
    await tester.pump();
    await tester.pump();
    expect(tester.takeException(), isNull);
    expect(copied, isEmpty);
  });

  testWidgets('once the verse is there it can be copied', (tester) async {
    await open(tester);
    engine.passage = _passage;
    // The provider tries again by itself.
    await tester.pump(const Duration(seconds: 1));
    await tester.pump();
    await tester.tap(find.byIcon(Icons.copy_outlined));
    await tester.pump();
    expect(copied, ['placeholder']);
    expect(find.byType(SnackBar), findsOneWidget);
  });
}
