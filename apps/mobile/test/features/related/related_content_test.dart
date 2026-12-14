import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/related/data/related_content.dart';
import 'package:madar_al_huda/features/related/presentation/open_related.dart';
import 'package:madar_al_huda/features/related/presentation/related_content_section.dart';
import 'package:material_ui/material_ui.dart';

Widget page(RelatedFetcher fetch, {String? skip}) => ProviderScope(
  overrides: [relatedFetcherProvider.overrideWithValue(fetch)],
  child: MaterialApp(
    locale: const Locale('en'),
    localizationsDelegates: AppLocalizations.localizationsDelegates,
    supportedLocales: AppLocalizations.supportedLocales,
    home: Scaffold(
      body: RelatedContentSection(type: 'article', id: 'a1', skipPrefix: skip),
    ),
  ),
);

Map<String, Object?> feed(List<Map<String, Object?>> items) => {
  'schemaVersion': 1,
  'items': items,
};

const verse = {
  'relationshipId': 'rel2-1',
  'type': 'quran_verse_range',
  'id': '2:183-185',
  'title': {'ar': 'البقرة 2:183-185', 'en': null},
  'description': {'ar': 'سبب', 'en': 'Why'},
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
    expect(() => decodeRelated({'schemaVersion': 2}), throwsFormatException);
  });

  test('every content type of the engine has a label and a way to open', () {
    const types = [
      'quran_surah',
      'quran_verse',
      'quran_verse_range',
      'tafsir',
      'hadith_book',
      'hadith_chapter',
      'hadith',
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
      'academy_track',
      'academy_lesson',
      'academy_activity',
      'academy_flashcard',
      'academy_assessment',
      'academy_question',
      'ramadan_session',
      'tafsir_journey_unit',
    ];
    for (final type in types) {
      expect(canOpenRelated(type, '2:255'), isTrue, reason: type);
    }
    expect(
      relatedRoute('quran_verse_range', '2:183-185'),
      AppRoutes.verse(2, 183),
    );
    expect(relatedRoute('tafsir', 'muyassar:2:255'), AppRoutes.verse(2, 255));
    expect(relatedRoute('quran_surah', '2'), AppRoutes.verse(2, 1));
    expect(
      relatedRoute('seerah_episode', 'seerah/e1'),
      AppRoutes.librarySection('seerah'),
    );
  });

  testWidgets('shows published links, and nothing when there are none', (
    tester,
  ) async {
    await tester.pumpWidget(page((_) async => decodeRelated(feed([verse]))));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('related-content')), findsOneWidget);
    expect(find.text('البقرة 2:183-185'), findsOneWidget);
    expect(find.textContaining('Why'), findsOneWidget);

    await tester.pumpWidget(const SizedBox());
    await tester.pumpWidget(
      page((_) async => decodeRelated(feed([verse])), skip: 'rel2-'),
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
