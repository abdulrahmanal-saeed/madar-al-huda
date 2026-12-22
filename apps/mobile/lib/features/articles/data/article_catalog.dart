import 'dart:async';
import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/hosted_feed.dart';
import '../../../core/content/managed_library.dart';
import '../../../core/localization/search_text.dart';

typedef ArticleRecord = Map<String, Object?>;

ArticleRecord articleRecord(Object? value) =>
    value is ArticleRecord ? value : const {};

String articleText(Object? value, bool ar) {
  final text = articleRecord(value)[ar ? 'ar' : 'en'];
  return text is String ? text : '';
}

List<String> articleStrings(Object? value) =>
    value is List ? value.whereType<String>().toList() : const [];

bool _id(Object? value) =>
    value is String && RegExp(r'^[a-z0-9][a-z0-9_-]{0,95}$').hasMatch(value);

bool _pair(Object? value) =>
    value is ArticleRecord &&
    value.keys.every((key) => key == 'ar' || key == 'en') &&
    value.values.every((value) => value is String);

/// The languages [article] really has. Both, unless the server says so.
Set<String> _locales(ArticleRecord article) => switch (article['locales']) {
  null => const {'ar', 'en'},
  final value => articleStrings(value).toSet(),
};

/// The language [article] is read in for a reader of Arabic ([ar]) or
/// English: its own, the one the owner lets stand in for it, or null when it
/// is not offered in that language.
String? articleReadingLanguage(ArticleRecord article, bool ar) {
  final language = ar ? 'ar' : 'en';
  final own = _locales(article);
  if (own.contains(language)) return language;
  final other = articleRecord(article['localeFallback'])[language];
  return own.contains(other) ? other! as String : null;
}

bool articleReadableIn(ArticleRecord article, bool ar) =>
    articleReadingLanguage(article, ar) != null;

/// [row] with the text of the language that stands in for a missing one,
/// where the owner allows it, and nothing at all in a language it does not
/// have. Text of a withdrawn language is dropped even if it was sent.
ArticleRecord _ownText(ArticleRecord row) {
  if (row['locales'] == null) return row;
  final reads = {
    for (final ar in [true, false])
      ar ? 'ar' : 'en': articleReadingLanguage(row, ar),
  };
  return {
    ...row,
    for (final field in ['title', 'description', 'body', 'references', 'tags'])
      if (row[field] case final ArticleRecord value)
        field: {
          for (final MapEntry(key: language, value: from) in reads.entries)
            if (from != null && value[from] != null) language: value[from],
        },
  };
}

bool _written(Object? value, Set<String> languages) =>
    _pair(value) &&
    languages.every((l) => articleText(value, l == 'ar').trim().isNotEmpty);

bool _bilingual(Object? value) =>
    _pair(value) &&
    articleText(value, true).trim().isNotEmpty &&
    articleText(value, false).trim().isNotEmpty;

Uri? articleUrl(Object? value) {
  final uri = value is String ? Uri.tryParse(value) : null;
  return uri != null &&
          uri.scheme == 'https' &&
          uri.host.isNotEmpty &&
          uri.userInfo.isEmpty
      ? uri
      : null;
}

class ArticleCatalog {
  const ArticleCatalog._(this.categories, this.articles, this.version);

  final List<ArticleRecord> categories;
  final List<ArticleRecord> articles;
  final String version;

  factory ArticleCatalog.decode(Object? value) {
    final feed = articleRecord(value);
    final rawCategories = feed['categories'];
    final rawArticles = feed['articles'];
    final version = feed['contentVersion'];
    if (feed['schemaVersion'] != 1 ||
        feed['kind'] != 'published_articles' ||
        version is! String ||
        version.isEmpty ||
        rawCategories is! List ||
        rawArticles is! List) {
      throw const FormatException('Invalid article catalog');
    }
    final categories = rawCategories.whereType<ArticleRecord>().toList();
    final articles = rawArticles
        .whereType<ArticleRecord>()
        .map(_ownText)
        .toList();
    if (categories.length != rawCategories.length ||
        articles.length != rawArticles.length) {
      throw const FormatException('Invalid article rows');
    }
    final categoryIds = <Object?>{};
    for (final category in categories) {
      if (!_id(category['id']) ||
          !_bilingual(category['title']) ||
          category['visible'] is! bool ||
          category['order'] is! int ||
          !categoryIds.add(category['id'])) {
        throw const FormatException('Invalid article category');
      }
    }
    final ids = <Object?>{};
    for (final article in articles) {
      final categoryId = article['categoryId'];
      if (!_id(article['id']) ||
          !ids.add(article['id']) ||
          article['status'] != 'published' ||
          _locales(article).isEmpty ||
          !const {'ar', 'en'}.containsAll(_locales(article)) ||
          !_written(article['title'], _locales(article)) ||
          !_written(article['body'], _locales(article)) ||
          (categoryId != null && !categoryIds.contains(categoryId))) {
        throw const FormatException('Invalid article');
      }
      for (final field in ['description', 'references']) {
        if (article[field] != null && !_pair(article[field])) {
          throw const FormatException('Invalid article text');
        }
      }
      for (final field in ['source', 'coverImage']) {
        final value = article[field];
        if (value != null && value != '' && articleUrl(value) == null) {
          throw const FormatException('Invalid article URL');
        }
      }
      final related = article['relatedIds'];
      if (related != null &&
          (related is! List || related.any((id) => !_id(id)))) {
        throw const FormatException('Invalid related article IDs');
      }
      final tags = article['tags'];
      if (tags != null &&
          (tags is! ArticleRecord ||
              tags.keys.any((key) => key != 'ar' && key != 'en') ||
              tags.values.any(
                (list) => list is! List || list.any((tag) => tag is! String),
              ))) {
        throw const FormatException('Invalid article tags');
      }
      if (article['featured'] != null && article['featured'] is! bool) {
        throw const FormatException('Invalid featured status');
      }
      for (final field in ['order', 'createdAt', 'updatedAt']) {
        final number = article[field];
        if (number != null && (number is! int || number < 0)) {
          throw const FormatException('Invalid article date or order');
        }
      }
    }
    final visible =
        categories.where((category) => category['visible'] == true).toList()
          ..sort(_ordered);
    final visibleIds = visible.map((row) => row['id']).toSet();
    final rows =
        articles
            .where(
              (row) =>
                  row['categoryId'] == null ||
                  visibleIds.contains(row['categoryId']),
            )
            .toList()
          ..sort(_ordered);
    return ArticleCatalog._(
      List.unmodifiable(visible),
      List.unmodifiable(rows),
      version,
    );
  }

  /// What a reader of this language is offered: an article withdrawn in it,
  /// with nothing allowed to stand in for it, is not listed.
  ArticleCatalog inLanguage(bool ar) =>
      articles.every((row) => articleReadableIn(row, ar))
      ? this
      : ArticleCatalog._(
          categories,
          List.unmodifiable(
            articles.where((row) => articleReadableIn(row, ar)),
          ),
          version,
        );

  static int _ordered(ArticleRecord a, ArticleRecord b) {
    final order = ((a['order'] as int?) ?? 0).compareTo(
      (b['order'] as int?) ?? 0,
    );
    return order != 0
        ? order
        : (a['id'] as String).compareTo(b['id'] as String);
  }

  ArticleRecord category(Object? id) {
    for (final category in categories) {
      if (category['id'] == id) return category;
    }
    return const {};
  }

  List<ArticleRecord> search(String query, {String? categoryId}) {
    final needle = normalizeSearch(query);
    return articles.where((row) {
      if (categoryId != null && row['categoryId'] != categoryId) return false;
      if (needle.isEmpty) return true;
      final tags = articleRecord(row['tags']);
      final terms = [
        for (final field in ['title', 'description', 'body'])
          for (final ar in [true, false]) articleText(row[field], ar),
        for (final ar in [true, false])
          articleText(category(row['categoryId'])['title'], ar),
        ...articleStrings(tags['ar']),
        ...articleStrings(tags['en']),
      ];
      return terms.any((term) => normalizeSearch(term).contains(needle));
    }).toList();
  }

  Set<String> _tags(ArticleRecord row) {
    final tags = articleRecord(row['tags']);
    return [
      ...articleStrings(tags['ar']),
      ...articleStrings(tags['en']),
    ].map(normalizeSearch).where((tag) => tag.isNotEmpty).toSet();
  }

  List<ArticleRecord> related(ArticleRecord current) {
    final seen = {current['id']};
    final result = <ArticleRecord>[];
    void add(ArticleRecord row) {
      if (seen.add(row['id'])) result.add(row);
    }

    for (final id in articleStrings(current['relatedIds'])) {
      for (final row in articles) {
        if (row['id'] == id) add(row);
      }
    }
    final tags = _tags(current);
    final matching =
        articles
            .where((row) => _tags(row).intersection(tags).isNotEmpty)
            .toList()
          ..sort((a, b) {
            final score = _tags(b)
                .intersection(tags)
                .length
                .compareTo(_tags(a).intersection(tags).length);
            return score != 0 ? score : _ordered(a, b);
          });
    for (final row in matching) {
      add(row);
    }
    if (current['categoryId'] != null) {
      for (final row in articles) {
        if (row['categoryId'] == current['categoryId']) add(row);
      }
    }
    return result.take(5).toList(growable: false);
  }

  List<ArticleRecord> latest() => [...articles]
    ..sort((a, b) {
      final date = ((b['createdAt'] as int?) ?? 0).compareTo(
        (a['createdAt'] as int?) ?? 0,
      );
      return date != 0 ? date : _ordered(a, b);
    });
}

String articleShareText(ArticleRecord row, bool ar, {bool full = true}) {
  final parts = [
    articleText(row['title'], ar),
    articleText(row['description'], ar),
    if (full) articleText(row['body'], ar),
    if (full && articleText(row['references'], ar).isNotEmpty)
      (ar ? 'المراجع:\n' : 'References:\n') +
          articleText(row['references'], ar),
    'مدار الهدى | Madar Al-Huda',
    if (_id(row['id']) &&
        row['status'] == 'published' &&
        row['sharePage'] == true)
      Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
        'article': row['id'] as String,
        'lang': ar ? 'ar' : 'en',
      }).toString(),
  ];
  return parts.where((part) => part.trim().isNotEmpty).join('\n\n');
}

final articleCatalogProvider = FutureProvider.autoDispose<ArticleCatalog?>((
  ref,
) {
  final timer = Timer(const Duration(minutes: 15), ref.invalidateSelf);
  ref.onDispose(timer.cancel);
  final lifecycle = AppLifecycleListener(onResume: ref.invalidateSelf);
  ref.onDispose(lifecycle.dispose);
  final legacy = ref.watch(managedLibraryProvider.future);
  return ref
      .watch(hostedFeedProvider)
      .load<ArticleCatalog?>(
        url: Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
          'feed': 'articles',
          'reader': '2',
        }),
        cacheName: 'madar-articles-v1',
        decode: ArticleCatalog.decode,
        fallback: () async {
          final bundle = jsonDecode(
            await rootBundle.loadString('assets/articles/catalog.json'),
          ) as ArticleRecord;
          final feed = await legacy;
          final lib = articleRecord(feed?['library']);
          if (lib['articles'] is List) {
            final rows = (lib['articles'] as List).whereType<ArticleRecord>();
            try {
              return ArticleCatalog.decode({
                ...bundle,
                'categories': lib['articleCategories'] ?? bundle['categories'],
                'articles': [
                  for (final row in rows) {...row, 'status': 'published'},
                ],
              });
            } on FormatException {
              // Keep the bundled edition.
            }
          }
          return ArticleCatalog.decode(bundle);
        },
      );
});
