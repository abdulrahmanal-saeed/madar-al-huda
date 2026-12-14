import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

/// One content item the server says is linked, however many published
/// relationships connect the two.
final class RelatedItem {
  const RelatedItem({
    required this.relationshipId,
    required this.type,
    required this.id,
    this.relationshipIds = const [],
    this.relationTypes = const [],
    this.incoming = false,
    this.parentId,
    this.variant,
    this.titleAr,
    this.titleEn,
    this.descriptionAr,
    this.descriptionEn,
  });

  final String relationshipId;
  final String type;
  final String id;
  final List<String> relationshipIds;
  final List<String> relationTypes;

  /// The page being read is the target of the relationship, not its source.
  final bool incoming;

  /// What holds the item: the lesson of an academy activity, the book of a
  /// hadith chapter, the level of a track.
  final String? parentId;
  final String? variant;
  final String? titleAr;
  final String? titleEn;
  final String? descriptionAr;
  final String? descriptionEn;

  String? title(String language) =>
      language == 'ar' ? titleAr ?? titleEn : titleEn ?? titleAr;
  String? description(String language) => language == 'ar'
      ? descriptionAr ?? descriptionEn
      : descriptionEn ?? descriptionAr;
}

typedef RelatedKey = ({String type, String id});

/// The `?feed=related` response. Rows the app cannot read are left out.
List<RelatedItem> decodeRelated(Object? data) {
  if (data is! Map || data['schemaVersion'] != 1 || data['items'] is! List) {
    throw const FormatException('Unsupported related content');
  }
  String? text(Object? value, String language) {
    final entry = value is Map ? value[language] : null;
    return entry is String && entry.trim().isNotEmpty ? entry.trim() : null;
  }

  List<String> strings(Object? value) =>
      value is List ? value.whereType<String>().toList() : const [];

  final items = <RelatedItem>[];
  for (final row
      in (data['items'] as List).whereType<Map<Object?, Object?>>()) {
    final relationshipId = row['relationshipId'];
    final type = row['type'];
    final id = row['id'];
    if (relationshipId is! String || type is! String || id is! String) continue;
    final parent = row['parent'];
    final variant = row['variant'];
    final ids = strings(row['relationshipIds']);
    items.add(
      RelatedItem(
        relationshipId: relationshipId,
        type: type,
        id: id,
        relationshipIds: ids.isEmpty ? [relationshipId] : ids,
        relationTypes: strings(row['relationTypes']),
        incoming: row['side'] == 'incoming',
        parentId: parent is String ? parent : null,
        variant: variant is String ? variant : null,
        titleAr: text(row['title'], 'ar'),
        titleEn: text(row['title'], 'en'),
        descriptionAr: text(row['description'], 'ar'),
        descriptionEn: text(row['description'], 'en'),
      ),
    );
  }
  return List.unmodifiable(items);
}

/// Fetches the published links of one record. Overridden in tests.
typedef RelatedFetcher = Future<List<RelatedItem>> Function(RelatedKey key);

final relatedFetcherProvider = Provider<RelatedFetcher>(
  (ref) => (key) async {
    final uri = Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
      'feed': 'related',
      'type': key.type,
      'id': key.id,
    });
    final response = await http.get(uri).timeout(const Duration(seconds: 10));
    if (response.statusCode != 200) {
      throw http.ClientException('related ${response.statusCode}', uri);
    }
    return decodeRelated(jsonDecode(utf8.decode(response.bodyBytes)));
  },
);

/// Related content is an extra: offline or on an error the page stays as is.
final relatedContentProvider = FutureProvider.autoDispose
    .family<List<RelatedItem>, RelatedKey>((ref, key) async {
      try {
        return await ref.watch(relatedFetcherProvider)(key);
      } on Object {
        return const [];
      }
    });
