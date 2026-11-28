import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/articles/data/article_catalog.dart';
import 'package:madar_al_huda/features/articles/data/article_reading.dart';

Map<String, Object?> pair(String ar, String en) => {'ar': ar, 'en': en};

Map<String, Object?> row(String id, String category, int order) => {
  'id': id,
  'categoryId': category,
  'title': pair('إِخْتِبَار $id', 'Synthetic $id'),
  'body': pair('نص اختبار', 'Synthetic content'),
  'references': pair('مرجع اختبار', 'Test reference'),
  'status': 'published',
  'sharePage': true,
  'order': order,
};

Map<String, Object?> fixture() => {
  'schemaVersion': 1,
  'kind': 'published_articles',
  'contentVersion': 'synthetic',
  'categories': [
    {
      'id': 'heart',
      'title': pair('القلب', 'Heart'),
      'visible': true,
      'order': 0,
    },
    {
      'id': 'hidden',
      'title': pair('اختبار', 'Hidden'),
      'visible': false,
      'order': 1,
    },
  ],
  'articles': [
    {
      ...row('first', 'heart', 0),
      'relatedIds': ['third', 'hidden-row', 'first'],
      'tags': {
        'en': ['tag'],
      },
    },
    {
      ...row('second', 'heart', 1),
      'tags': {
        'en': ['tag'],
      },
    },
    row('third', 'heart', 2),
    row('hidden-row', 'hidden', 3),
  ],
};

void main() {
  test('local Arabic search, visibility and deterministic related ranking', () {
    final catalog = ArticleCatalog.decode(fixture());
    expect(catalog.articles, hasLength(3));
    expect(catalog.search('اختبار'), hasLength(3));
    expect(catalog.search('SYNTHETIC'), hasLength(3));
    expect(catalog.search('tag'), hasLength(2));
    expect(catalog.related(catalog.articles.first).map((row) => row['id']), [
      'third',
      'second',
    ]);
  });

  test('duplicate and unpublished data cannot replace a valid catalog', () {
    final feed = fixture();
    final rows = feed['articles'] as List;
    rows.add(rows.first);
    expect(() => ArticleCatalog.decode(feed), throwsFormatException);
    rows.removeLast();
    (rows.first as Map)['status'] = 'draft';
    expect(() => ArticleCatalog.decode(feed), throwsFormatException);
  });

  test('sharing is offline and includes references without external URL', () {
    final row = ArticleCatalog.decode(fixture()).articles.first;
    expect(articleShareText(row, false), contains('Test reference'));
    expect(articleShareText(row, false), contains('article=first'));
    expect(articleShareText(row, true), contains('مرجع اختبار'));
    expect(articleUrl(row['source']), isNull);
  });

  test('offline restart retains last valid article catalog', () async {
    final dir = await Directory.systemTemp.createTemp('madar-article-test');
    addTearDown(() => dir.delete(recursive: true));
    final url = Uri.https('example.test', '/articles');
    final initial = MockClient(
      (_) async => http.Response(
        jsonEncode(fixture()),
        200,
        headers: {'content-type': 'application/json', 'etag': '"v1"'},
      ),
    );
    addTearDown(initial.close);
    Future<ArticleCatalog> load(http.Client client) =>
        HostedFeed(client, () async => dir).load(
          url: url,
          cacheName: 'article-test',
          decode: ArticleCatalog.decode,
          fallback: () async => throw StateError('Unexpected fallback'),
        );
    expect((await load(initial)).articles, hasLength(3));
    final bad = MockClient(
      (_) async => http.Response(
        '{"schemaVersion":999}',
        200,
        headers: {'content-type': 'application/json'},
      ),
    );
    addTearDown(bad.close);
    expect((await load(bad)).articles, hasLength(3));
    final offline = MockClient(
      (_) async => throw http.ClientException('offline'),
    );
    addTearDown(offline.close);
    expect((await load(offline)).search('اختبار'), hasLength(3));
  });

  test('favorites persist independently of content versions', () async {
    final store = InMemoryKeyValueStore();
    ProviderContainer container() => ProviderContainer(
      overrides: [keyValueStoreProvider.overrideWithValue(store)],
    );
    final first = container();
    await first.read(articleReadingProvider.notifier).toggleFavorite('first');
    first.dispose();
    final next = container();
    addTearDown(next.dispose);
    expect(next.read(articleReadingProvider).favorites, ['first']);
    await next.read(articleReadingProvider.notifier).toggleFavorite('first');
    expect(next.read(articleReadingProvider).favorites, isEmpty);
  });
}
