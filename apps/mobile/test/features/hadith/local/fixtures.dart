// Synthetic, test-only package data. These strings are placeholders, not
// hadith text, and must never be bundled with the app.
import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

DatabaseFactory testDatabaseFactory() {
  sqfliteFfiInit();
  return databaseFactoryFfiNoIsolate;
}

Map<String, Object?> testSource({
  String id = 'test-source',
  String redistribution = 'allowed',
}) => {
  'id': id,
  'name': {'ar': 'مصدر اختبار', 'en': 'Test source'},
  'publisher': 'Test publisher',
  'version': '1.0.0',
  'redistribution': redistribution,
  'modification': 'forbidden',
  'credit': {'ar': 'مصدر اختبار', 'en': 'Test source'},
};

Map<String, Object?> testHadith(
  String stableId, {
  String? legacyId,
  int revision = 1,
  String textAr = 'نص اختبار',
  String textEn = 'Test text',
  String titleAr = 'عنوان اختبار',
  String titleEn = 'Test title',
  String status = 'published',
  List<String> topics = const [],
  List<Map<String, Object?>> gradings = const [],
}) => {
  'stableId': stableId,
  'legacyId': ?legacyId,
  'revision': revision,
  'reviewStatus': status,
  'title': {'ar': titleAr, 'en': titleEn},
  'text': {'ar': textAr, 'en': textEn},
  'narrator': {'ar': 'راوي اختبار', 'en': 'Test narrator'},
  'explanation': {'ar': 'شرح اختبار', 'en': ''},
  'takhrij': {'ar': 'تخريج اختبار', 'en': 'Test takhrij'},
  'sources': {'text': 'test-source', 'explanation': 'test-source'},
  'sourceVersion': '1.0.0',
  'references': [
    {
      'book': {'ar': 'كتاب مرجع', 'en': 'Reference book'},
      'number': '7',
    },
  ],
  'gradings': gradings,
  'benefits': [
    {
      'text': {'ar': 'فائدة اختبار', 'en': 'Test benefit'},
      'sourceId': 'test-source',
    },
  ],
  'words': [
    {
      'word': 'كلمة',
      'meaning': {'ar': 'معنى', 'en': ''},
    },
  ],
  'topics': topics,
};

/// A package with [count] synthetic hadiths in one book.
Map<String, Object?> testPackage({
  String id = 'test-book',
  String version = '1.0.0',
  int count = 3,
  String bookId = 'book-a',
  String stablePrefix = 'mh:test',
  List<Map<String, Object?>>? hadiths,
  List<Map<String, Object?>>? entries,
  List<Map<String, Object?>>? sources,
  List<Map<String, Object?>>? chapters,
  Map<String, Object?>? extra,
}) {
  final rows =
      hadiths ??
      [
        for (var i = 1; i <= count; i++)
          testHadith('$stablePrefix-$i', legacyId: '${9000 + i}'),
      ];
  return {
    'schemaVersion': 1,
    'kind': 'hadith_package',
    'package': {
      'id': id,
      'version': version,
      'titles': {'ar': 'حزمة اختبار', 'en': 'Test package'},
    },
    'sources': sources ?? [testSource()],
    'books': [
      {
        'id': bookId,
        'title': {'ar': 'كتاب اختبار', 'en': 'Test book'},
        'author': {'ar': 'مؤلف', 'en': 'Author'},
        'sortOrder': 1,
      },
    ],
    'chapters':
        chapters ??
        [
          {
            'id': '$bookId-ch1',
            'bookId': bookId,
            'title': {'ar': 'باب اختبار', 'en': 'Test chapter'},
            'sortOrder': 1,
          },
        ],
    'topics': [
      {
        'id': 'topic-1',
        'title': {'ar': 'موضوع', 'en': 'Topic'},
      },
    ],
    'hadiths': rows,
    'entries':
        entries ??
        [
          for (final (i, row) in rows.indexed)
            {
              'id': '$bookId:${i + 1}',
              'hadithId': row['stableId'],
              'bookId': bookId,
              'chapterId': '$bookId-ch1',
              'number': '${i + 1}',
              'order': i + 1,
            },
        ],
    ...?extra,
  };
}

List<int> gzipJson(Object? json) => gzip.encode(utf8.encode(jsonEncode(json)));

String sha256Hex(List<int> bytes) => sha256.convert(bytes).toString();
