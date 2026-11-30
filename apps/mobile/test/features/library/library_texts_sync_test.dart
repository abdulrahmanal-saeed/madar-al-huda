import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/content/managed_library.dart';
import 'package:madar_al_huda/features/articles/data/article_catalog.dart';
import 'package:madar_al_huda/features/fiqh/data/fiqh_catalog.dart';
import 'package:madar_al_huda/features/learning/data/episode_texts.dart';
import 'package:madar_al_huda/features/learning/data/learning_catalog.dart';
import 'package:madar_al_huda/features/learning/data/prophet_stories.dart';
import 'package:madar_al_huda/features/library/application/library_texts_sync.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  Future<List<String>> run(WidgetTester tester, {required bool enabled}) async {
    final loaded = <String>[];
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          libraryTextsSyncProvider.overrideWithValue(enabled),
          managedLibraryProvider.overrideWith((ref) async {
            loaded.add('library');
            return null;
          }),
          articleCatalogProvider.overrideWith((ref) async {
            loaded.add('articles');
            return null;
          }),
          fiqhCatalogProvider.overrideWith((ref) async {
            loaded.add('fiqh');
            return null;
          }),
          prophetStoriesProvider.overrideWith((ref) async {
            loaded.add('stories');
            return const <LearningSeries>[];
          }),
          episodeTextIndexProvider.overrideWith(
            (ref) async => {
              'nuh:1': 'v1',
              'nuh:2': 'v1',
              'seerah-season-aaaaaaaaaaaaaaaa:3': 'v2',
              'broken': 'v1',
            },
          ),
          episodeTextProvider.overrideWith((ref, key) async {
            loaded.add('text ${key.series} ${key.episode}');
            return const EpisodeText(ar: 'نص', en: '');
          }),
        ],
        child: MaterialApp(
          home: LibraryTextsSync(
            online: () async => true,
            child: const SizedBox(),
          ),
        ),
      ),
    );
    await tester.pump(const Duration(seconds: 9));
    await tester.pumpAndSettle();
    return loaded;
  }

  testWidgets('keeps every catalog and episode text on the device', (
    tester,
  ) async {
    final loaded = await run(tester, enabled: true);
    expect(
      loaded,
      containsAll([
        'library',
        'articles',
        'fiqh',
        'stories',
        'text nuh 1',
        'text nuh 2',
        'text seerah-season-aaaaaaaaaaaaaaaa 3',
      ]),
    );
    expect(loaded.where((item) => item.startsWith('text')), hasLength(3));
  });

  testWidgets('does nothing where it is off (tests, the web)', (tester) async {
    expect(await run(tester, enabled: false), isEmpty);
  });
}
