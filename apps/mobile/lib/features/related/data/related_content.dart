import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

/// One published link from a piece of content to another.
final class RelatedItem {
  const RelatedItem({
    required this.relationshipId,
    required this.type,
    required this.id,
    this.titleAr,
    this.titleEn,
    this.descriptionAr,
    this.descriptionEn,
  });

  final String relationshipId;
  final String type;
  final String id;
  final String? titleAr;
  final String? titleEn;
  final String? descriptionAr;
  final String? descriptionEn;

  /// The words in the reader's language, or in the other one when the source
  /// has only that.
  String? title(String language) =>
      language == 'ar' ? titleAr ?? titleEn : titleEn ?? titleAr;

  String? description(String language) => language == 'ar'
      ? descriptionAr ?? descriptionEn
      : descriptionEn ?? descriptionAr;
}

/// What identifies the content being read.
typedef RelatedKey = ({String type, String id});

/// Reads the `?feed=related` answer. Rows missing what a link needs are left
/// out rather than shown broken.
List<RelatedItem> decodeRelated(Object? value) {
  if (value is! Map || value['schemaVersion'] != 1 || value['items'] is! List) {
    throw const FormatException('Invalid related content');
  }
  String? words(Object? map, String language) {
    final text = map is Map ? map[language] : null;
    return text is String && text.trim().isNotEmpty ? text : null;
  }

  return [
    for (final row in value['items'] as List)
      if (row is Map &&
          row['relationshipId'] is String &&
          row['type'] is String &&
          row['id'] is String)
        RelatedItem(
          relationshipId: row['relationshipId'] as String,
          type: row['type'] as String,
          id: row['id'] as String,
          titleAr: words(row['title'], 'ar'),
          titleEn: words(row['title'], 'en'),
          descriptionAr: words(row['description'], 'ar'),
          descriptionEn: words(row['description'], 'en'),
        ),
  ];
}

typedef RelatedFetcher = Future<List<RelatedItem>> Function(RelatedKey key);

final relatedFetcherProvider = Provider<RelatedFetcher>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  return (key) async {
    final response = await client
        .get(
          Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
            'feed': 'related',
            'type': key.type,
            'id': key.id,
          }),
        )
        .timeout(const Duration(seconds: 10));
    if (response.statusCode != 200) return const [];
    return decodeRelated(jsonDecode(utf8.decode(response.bodyBytes)));
  };
});

/// Related content is an addition to a page: offline, or when the server has
/// none, the page is simply as before.
final relatedContentProvider = FutureProvider.autoDispose
    .family<List<RelatedItem>, RelatedKey>((ref, key) async {
      try {
        return await ref.watch(relatedFetcherProvider)(key);
      } on Object {
        return const [];
      }
    });
