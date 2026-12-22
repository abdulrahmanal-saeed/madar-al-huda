import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/articles/data/article_catalog.dart';

// M4-04 (REQ-035): the feed the server now builds for an article with a lifecycle must still be read by the shipped parser, and the
// shipped parser must still refuse what the server must never send (a draft, a withdrawn row, a missing language).

Map<String, Object?> pair(String ar, String en) => {'ar': ar, 'en': en};

Map<String, Object?> row(String id, {Map<String, Object?> extra = const {}}) =>
    {
      'id': id,
      'categoryId': 'heart',
      'title': pair('عنوان $id', 'Title $id'),
      'body': pair('نص $id', 'Body $id'),
      'references': pair('مرجع', 'Reference'),
      'status': 'published',
      'sharePage': true,
      'order': 0,
      ...extra,
    };

Map<String, Object?> feed(List<Map<String, Object?>> articles) => {
  'schemaVersion': 1,
  'kind': 'published_articles',
  'contentVersion': 'v-$articles',
  'categories': [
    {
      'id': 'heart',
      'title': pair('القلب', 'Heart'),
      'visible': true,
      'order': 0,
    },
  ],
  'articles': articles,
};

void main() {
  test('a translation withdrawn on the server: the Arabic text stands in and the shipped parser reads it', () {
    final catalog = ArticleCatalog.decode(
      feed([
        row(
          'single',
          extra: {
            // What the server's articleFeedRow produces when English is switched off and Arabic may stand in for it.
            'title': pair('عنوان single', 'عنوان single'),
            'body': pair('نص single', 'نص single'),
            'locales': ['ar'],
            'localeFallback': {'en': 'ar'},
          },
        ),
      ]),
    );
    expect(catalog.articles, hasLength(1));
    expect(articleText(catalog.articles.single['body'], false), 'نص single');
    expect(articleText(catalog.articles.single['title'], true), isNotEmpty);
  });

  test('the shipped parser ignores the new fields and keeps reading legacy rows next to them', () {
    final catalog = ArticleCatalog.decode(
      feed([
        row('legacy'),
        row(
          'later',
          extra: {
            'locales': ['ar', 'en'],
          },
        ),
        row(
          'single',
          extra: {
            'locales': ['en'],
            'localeFallback': {'ar': 'en'},
          },
        ),
      ]),
    );
    expect(catalog.articles.map((article) => article['id']).toSet(), {
      'legacy',
      'later',
      'single',
    });
    expect(
      catalog.articles
          .firstWhere((a) => a['id'] == 'legacy')
          .containsKey('locales'),
      isFalse,
    );
  });

  test('what the server must never send is refused: a draft row, a missing language, an unlisted category', () {
    final draft = feed([
      row('draft', extra: {'status': 'draft'}),
    ]);
    expect(() => ArticleCatalog.decode(draft), throwsFormatException);
    final noEnglish = feed([
      row('x', extra: {'body': pair('نص', '')}),
    ]);
    expect(() => ArticleCatalog.decode(noEnglish), throwsFormatException);
    final noSuchCategory = feed([
      row('y', extra: {'categoryId': 'withdrawn-category'}),
    ]);
    expect(() => ArticleCatalog.decode(noSuchCategory), throwsFormatException);
  });

  test('a lifecycle object is private: nothing in the parsed record exposes withdrawal or embargo state', () {
    final catalog = ArticleCatalog.decode(feed([row('a')]));
    expect(catalog.articles.single.keys, isNot(contains('lifecycle')));
  });
}
