import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/content/managed_library.dart';
import 'package:madar_al_huda/features/quran/data/chapter_reciters.dart';
import 'package:madar_al_huda/features/quran/data/hosted_mushaf.dart';

/// The Quran settings as the real dashboard serves them, not as a test
/// imagines them: hosting/tests/quran_editions_http_test.php publishes them
/// from its own pages and writes this file (MADAR_CAPTURE_FEEDS).
void main() {
  final feeds = jsonDecode(
    File('test/fixtures/quran/feeds.json').readAsStringSync(),
  ) as Map<String, Object?>;

  Future<ProviderContainer> app(String moment) async {
    final container = ProviderContainer(
      overrides: [
        managedLibraryProvider.overrideWith(
          (_) async => feeds[moment]! as Map<String, Object?>,
        ),
      ],
    );
    addTearDown(container.dispose);
    container
      ..listen(publishedMushafsProvider, (_, _) {})
      ..listen(audioSourcesProvider, (_, _) {});
    await container.read(managedLibraryProvider.future);
    return container;
  }

  test('a mushaf published in the dashboard is offered in the app', () async {
    final published = (await app('published')).read(publishedMushafsProvider);
    expect(published.known, isTrue);
    expect(published.hosted.map((m) => m.key), ['trial-print']);
    expect(published.stoppedHosted, isEmpty);
  });

  test('stopping it in the dashboard stops it in the app', () async {
    final published = (await app('stopped')).read(publishedMushafsProvider);
    expect(published.hosted, isEmpty);
    expect(published.stoppedHosted.map((m) => m.key), ['trial-print']);
  });

  test('the order of the audio sources reaches the app', () async {
    expect(
      (await app('published')).read(audioSourcesProvider),
      AudioSourceKey.all,
    );
    expect((await app('sources')).read(audioSourcesProvider), [
      AudioSourceKey.publisher,
      AudioSourceKey.foundation,
    ]);
  });
}
