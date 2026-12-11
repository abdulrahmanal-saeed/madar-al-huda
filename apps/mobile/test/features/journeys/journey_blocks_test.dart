import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/articles/data/article_catalog.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_app_data.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_definition.dart';
import 'package:madar_al_huda/features/journeys/presentation/journey_blocks.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:material_ui/material_ui.dart';

/// Placeholder records only; there is no religious text.
final articles = ArticleCatalog.decode({
  'schemaVersion': 1,
  'kind': 'published_articles',
  'contentVersion': 'test-1',
  'categories': <Object?>[],
  'articles': [
    {
      'id': 'test-article-1',
      'status': 'published',
      'title': {'ar': 'مقال اختبار', 'en': 'Test article'},
      'body': {'ar': 'نص اختبار', 'en': 'Placeholder body'},
      'description': {'ar': 'وصف اختبار', 'en': 'Placeholder summary'},
    },
  ],
});

JourneyContentBlock block(String type, {String? kind, String? id}) =>
    JourneyContentBlock(
      id: 'b1',
      type: type,
      reference: kind == null
          ? null
          : JourneyContentReference(kind: kind, id: id!),
    );

Future<void> pump(
  WidgetTester tester,
  Widget child, {
  List<dynamic> overrides = const [],
  Locale locale = const Locale('en'),
  MushafEdition? mushaf,
}) async {
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        articleCatalogProvider.overrideWith((_) async => articles),
        hadithRecordProvider.overrideWith((_, _) async => null),
        ...overrides.cast(),
        // The Mushaf data stays loading unless a test supplies it.
        if (mushaf == null)
          mushafEditionProvider.overrideWith(
            (_) => Completer<MushafEdition>().future,
          )
        else
          mushafEditionProvider.overrideWith((_) => mushaf),
      ],
      child: MaterialApp(
        locale: locale,
        supportedLocales: const [Locale('en'), Locale('ar')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: Scaffold(body: SingleChildScrollView(child: child)),
      ),
    ),
  );
  await tester.pumpAndSettle();
}

const unavailable = 'This part is not available yet.';

void main() {
  testWidgets('a published article shows through the article catalog', (
    tester,
  ) async {
    await pump(
      tester,
      JourneyBlockView(
        block: block('article', kind: 'article', id: 'test-article-1'),
      ),
    );
    expect(find.text('Test article'), findsOneWidget);
    expect(find.text('Placeholder summary'), findsOneWidget);
  });

  testWidgets('a missing or unpublished record is never guessed at', (
    tester,
  ) async {
    await pump(
      tester,
      Column(
        children: [
          JourneyBlockView(
            block: block('article', kind: 'article', id: 'NOT-PUBLISHED'),
          ),
          JourneyBlockView(
            block: block('hadith', kind: 'hadith', id: 'H-MISSING'),
          ),
          JourneyBlockView(
            block: block('story', kind: 'seerah', id: 'S-1'),
          ),
          JourneyBlockView(
            block: block(
              'media',
              kind: 'media',
              id: 'https://example.com/a.mp3',
            ),
          ),
          JourneyBlockView(
            block: block('quran', kind: 'quran-range', id: '2:9-3'),
          ),
        ],
      ),
    );
    expect(find.text(unavailable), findsNWidgets(5));
    expect(find.textContaining('NOT-PUBLISHED'), findsNothing);
    expect(find.textContaining('example.com'), findsNothing);
  });

  testWidgets('text blocks show reviewed words and nothing without them', (
    tester,
  ) async {
    await pump(
      tester,
      Column(
        children: [
          JourneyBlockView(
            block: block('reflection'),
            text: 'Placeholder reflection',
          ),
          JourneyBlockView(block: block('overview')),
          JourneyBlockView(
            block: block('vocabulary'),
            vocabulary: const [(term: 'Term', meaning: 'Placeholder meaning')],
          ),
        ],
      ),
    );
    expect(find.text('Reflection'), findsOneWidget);
    expect(find.text('Placeholder reflection'), findsOneWidget);
    expect(find.text('Overview'), findsNothing);
    expect(find.text(unavailable), findsOneWidget);
    expect(find.text('Vocabulary'), findsOneWidget);
    expect(find.text('Term: Placeholder meaning'), findsNothing);
    expect(find.bySemanticsLabel('Term: Placeholder meaning'), findsOneWidget);
  });

  testWidgets('a Quran range opens the Mushaf at its first verse', (
    tester,
  ) async {
    await pump(
      tester,
      JourneyBlockView(
        block: block('quran', kind: 'quran-range', id: '2:1-5'),
      ),
    );
    expect(find.text('Read in the Mushaf'), findsOneWidget);
    expect(find.text('Surah 2, verses 1–5'), findsOneWidget);
  });

  testWidgets('a Quran range names its surah in Arabic-Indic digits', (
    tester,
  ) async {
    final edition = await tester.runAsync(() => MushafEdition.load(rootBundle));
    await pump(
      tester,
      JourneyBlockView(
        block: block('quran', kind: 'quran-range', id: '2:183-185'),
      ),
      locale: const Locale('ar'),
      mushaf: edition,
    );
    final surah = edition!.surahs[1].name('ar');
    expect(find.text('$surah ١٨٣–١٨٥'), findsOneWidget);
    expect(find.textContaining(':'), findsNothing);
    expect(find.textContaining('185'), findsNothing);
  });

  test('Quran range labels keep the surah before the verses', () {
    const range = (surah: 2, from: 183, to: 185);
    expect(quranRangeLabel('ar', range, surahName: 'البقرة'), 'البقرة ١٨٣–١٨٥');
    expect(
      quranRangeLabel('en', range, surahName: 'Al-Baqarah'),
      'Al-Baqarah 183–185',
    );
    expect(quranRangeLabel('ar', range), 'سورة ٢، الآيات ١٨٣–١٨٥');
    expect(quranRangeLabel('en', range), 'Surah 2, verses 183–185');
    expect(
      quranRangeLabel('ar', (surah: 1, from: 7, to: 7), surahName: 'الفاتحة'),
      'الفاتحة ٧',
    );
    expect(
      quranRangeLabel('ar', (surah: 1, from: 7, to: 7)),
      'سورة ١، الآية ٧',
    );
  });

  test('Quran ranges are bounded', () {
    expect(parseQuranRange('1:1-7'), (surah: 1, from: 1, to: 7));
    expect(parseQuranRange('115:1-2'), isNull);
    expect(parseQuranRange('2:0-1'), isNull);
    expect(parseQuranRange('2:5-1'), isNull);
    expect(parseQuranRange('2:1'), isNull);
  });
}
