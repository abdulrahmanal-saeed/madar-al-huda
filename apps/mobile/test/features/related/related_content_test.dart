import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/related/data/related_content.dart';
import 'package:madar_al_huda/features/related/data/related_refs.dart';
import 'package:madar_al_huda/features/related/presentation/open_related.dart';
import 'package:madar_al_huda/features/related/presentation/related_content_section.dart';
import 'package:material_ui/material_ui.dart';

Widget page(RelatedFetcher fetch, {String? skip, String locale = 'en'}) =>
    ProviderScope(
      overrides: [relatedFetcherProvider.overrideWithValue(fetch)],
      child: MaterialApp(
        locale: Locale(locale),
        localizationsDelegates: AppLocalizations.localizationsDelegates,
        supportedLocales: AppLocalizations.supportedLocales,
        home: Scaffold(
          body: RelatedContentSection(
            type: 'article',
            id: 'a1',
            skipPrefix: skip,
          ),
        ),
      ),
    );

Map<String, Object?> feed(List<Map<String, Object?>> items) => {
  'schemaVersion': 1,
  'items': items,
};

const verse = {
  'relationshipId': 'rel2-1',
  'relationshipIds': ['rel2-1', 'rel-2'],
  'type': 'quran_verse_range',
  'id': '2:183-185',
  'title': {'ar': 'البقرة 2:183-185', 'en': null},
  'description': {'ar': 'سبب', 'en': 'Why'},
};

RelatedItem item(String type, String id, {String? parent, String? variant}) =>
    RelatedItem(
      relationshipId: 'rel2-x',
      type: type,
      id: id,
      parentId: parent,
      variant: variant,
    );

const library = <String, Object?>{
  'appearance': {
    'sections': [
      {
        'id': 's-seerah',
        'kind': 'links',
        'contentType': 'seerah',
        'seasons': [
          {
            'id': 'season-1',
            'episodes': [
              {'id': 'ep-1', 'number': 3},
            ],
          },
        ],
      },
      {
        'id': 's-companions',
        'kind': 'links',
        'contentType': 'companions',
        'seasons': [
          {
            'id': 'season-2',
            'episodes': [
              {'id': 'ep-9', 'number': 1},
            ],
          },
        ],
      },
    ],
  },
};

void main() {
  test('reads the feed and leaves out rows that cannot be a link', () {
    final items = decodeRelated(
      feed([
        verse,
        {'type': 'article'},
      ]),
    );
    expect(items.single.title('en'), 'البقرة 2:183-185');
    expect(items.single.description('en'), 'Why');
    expect(items.single.relationshipIds, ['rel2-1', 'rel-2']);
    expect(() => decodeRelated({'schemaVersion': 2}), throwsFormatException);
  });

  test('an item is offered only when that item itself can be opened', () {
    const direct = [
      'quran_surah',
      'quran_verse',
      'quran_verse_range',
      'tafsir',
      'hadith',
      'hadith_book',
      'fiqh_category',
      'fiqh_issue',
      'adhkar',
      'hisn',
      'dua',
      'merit',
      'name_of_allah',
      'article',
      'lesson',
      'quiz',
      'prophet_story',
      'prophet_episode',
      'seerah_season',
      'seerah_episode',
      'companion_story',
      'companion_episode',
      'library_series',
      'library_episode',
      'academy_level',
      'academy_lesson',
      'ramadan_session',
    ];
    for (final type in direct) {
      expect(canOpenRelated(item(type, '2:255')), isTrue, reason: type);
    }
    // These are found through what holds them.
    for (final type in [
      'hadith_chapter',
      'academy_track',
      'academy_activity',
      'academy_flashcard',
      'academy_question',
      'academy_assessment',
    ]) {
      expect(canOpenRelated(item(type, 'x')), isFalse, reason: type);
      expect(
        canOpenRelated(item(type, 'x', parent: 'p')),
        isTrue,
        reason: type,
      );
    }
    expect(
      canOpenRelated(item('academy_assessment', 'e1', variant: 'exam')),
      isTrue,
    );
    expect(canOpenRelated(item('future_journey_session', 'f1')), isFalse);
    expect(canOpenRelated(item('tafsir_media_episode', 'm1')), isFalse);
    expect(
      relatedRoute('quran_verse_range', '2:183-185'),
      AppRoutes.verse(2, 183),
    );
    expect(relatedRoute('dua', '7:89'), AppRoutes.verse(7, 89));
  });

  test('library ids map to series and episodes, and back', () {
    expect(episodeRelatedKey(library, 's-seerah-season-1', 3), (
      type: 'seerah_episode',
      id: 's-seerah/ep-1',
    ));
    expect(episodeRelatedKey(library, 's-companions-season-2', 1), (
      type: 'companion_story',
      id: 's-companions/ep-9',
    ));
    expect(episodeRelatedKey(library, 'adam', 2), (
      type: 'prophet_episode',
      id: 'adam/2',
    ));
    expect(seriesRelatedKey(library, 's-seerah-season-1'), (
      type: 'seerah_season',
      id: 's-seerah/season-1',
    ));
    expect(seriesRelatedKey(library, 's-companions-season-2'), isNull);
    final found = findLibraryItem(library, 's-seerah/ep-1');
    expect(found?.seriesId, 's-seerah-season-1');
    expect(found?.number, 3);
    expect(findLibraryItem(library, 's-seerah/season-1')?.number, isNull);
    expect(findLibraryItem(library, 's-seerah/missing'), isNull);
  });

  testWidgets('shows published links, and nothing when there are none', (
    tester,
  ) async {
    await tester.pumpWidget(page((_) async => decodeRelated(feed([verse]))));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('related-content')), findsOneWidget);
    expect(find.text('البقرة 2:183-185'), findsOneWidget);
    expect(find.textContaining('Why'), findsOneWidget);

    // The page already lists one of the links behind this item.
    await tester.pumpWidget(const SizedBox());
    await tester.pumpWidget(
      page((_) async => decodeRelated(feed([verse])), skip: 'rel-'),
    );
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('related-content')), findsNothing);
  });

  testWidgets('offline leaves the page as it was', (tester) async {
    await tester.pumpWidget(page((_) async => throw Exception('offline')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('related-content')), findsNothing);
    expect(tester.takeException(), isNull);
  });
}
