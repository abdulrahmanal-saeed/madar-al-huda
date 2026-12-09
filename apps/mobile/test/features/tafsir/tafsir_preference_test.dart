import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/tafsir/application/tafsir_providers.dart';

import 'fixtures.dart';

void main() {
  late ProviderContainer container;
  late InMemoryKeyValueStore store;

  setUp(() {
    store = InMemoryKeyValueStore();
    container = ProviderContainer(
      overrides: [keyValueStoreProvider.overrideWithValue(store)],
    );
    addTearDown(container.dispose);
  });

  test('the English interface opens the English Ibn Kathir first', () {
    final manifest = manifestWith([
      book(id: 'ar-ibn-kathir', language: 'ar', order: 1),
      book(id: 'en-ibn-kathir', language: 'en', order: 3),
    ]);
    final preference = container.read(tafsirPreferredProvider.notifier);
    expect(preference.resolve(manifest, 'en'), 'en-ibn-kathir');
    expect(preference.resolve(manifest, 'ar'), 'ar-ibn-kathir');
  });

  test('a saved choice is kept in either language', () async {
    final manifest = manifestWith([
      book(id: 'ar-ibn-kathir', language: 'ar', order: 1),
      book(id: 'en-ibn-kathir', language: 'en', order: 3),
    ]);
    final preference = container.read(tafsirPreferredProvider.notifier);
    await preference.select('ar-al-tabari');
    // Not published any more: fall back to the language default, not to a
    // book the user never chose.
    expect(preference.resolve(manifest, 'en'), 'en-ibn-kathir');
  });

  test('the saved book survives a restart', () async {
    final manifest = manifestWith([
      book(id: 'ar-ibn-kathir', language: 'ar', order: 1),
      book(id: 'en-ibn-kathir', language: 'en', order: 3),
    ]);
    await container
        .read(tafsirPreferredProvider.notifier)
        .select('en-ibn-kathir');
    final second = ProviderContainer(
      overrides: [keyValueStoreProvider.overrideWithValue(store)],
    );
    addTearDown(second.dispose);
    // Without a resolver the state is the new provider's initial read.
    expect(second.read(tafsirPreferredProvider), 'en-ibn-kathir');
    expect(
      second.read(tafsirPreferredProvider.notifier).resolve(manifest, 'ar'),
      'en-ibn-kathir',
    );
  });

  test('no books gives no choice', () {
    expect(
      container
          .read(tafsirPreferredProvider.notifier)
          .resolve(manifestWith(const []), 'ar'),
      isNull,
    );
  });

  test('clearing the choice returns to the language default', () async {
    final preference = container.read(tafsirPreferredProvider.notifier);
    await preference.select('en-ibn-kathir');
    await preference.select(null);
    expect(store.getString(TafsirPreference.key), isNull);
    expect(
      preference.resolve(
        manifestWith([book(id: 'ar-ibn-kathir', language: 'ar')]),
        'ar',
      ),
      'ar-ibn-kathir',
    );
  });
}
