// Synthetic fixtures for the tafsir tests. They are placeholder strings, not
// tafsir text, and are never shipped with the app.

import 'package:madar_al_huda/features/tafsir/domain/tafsir_models.dart';

Map<String, Object?> bookJson({
  String id = 'test-tafsir',
  String version = '1.0.0',
  String language = 'ar',
  String url =
      'https://example.test/tafsir-data/test-tafsir/1.0.0/tafsir.db.gz',
  String? overridesSha,
}) => {
  'id': id,
  'name_ar': 'تفسير اختبار',
  'name_en': 'Test Tafsir',
  'author_ar': 'مؤلف اختبار',
  'author_en': 'Test author',
  'language': language,
  'direction': language == 'en' ? 'ltr' : 'rtl',
  'version': version,
  'download_url': url,
  'coverage': {
    'surahs': 114,
    'ayahs': 6236,
    'text_entries': 2,
    'reference_entries': 1,
  },
  'artifact': {
    'path': 'test-tafsir/$version/tafsir.db.gz',
    'compression': 'gzip',
    'bytes': 1000,
    'sha256': 'a' * 64,
    'uncompressed_bytes': 4096,
    'uncompressed_sha256': 'b' * 64,
  },
  'order': 1,
  'enabled': true,
  if (overridesSha != null)
    'overrides': {
      'path': 'test-tafsir/$version/edits-0123456789ab.json',
      'sha256': overridesSha,
      'count': 1,
    },
};

Map<String, Object?> manifestJson({
  int schema = 1,
  List<Map<String, Object?>>? books,
}) => {
  'schema_version': schema,
  'dataset_version': '1.0.0',
  'books': books ?? [bookJson()],
};

TafsirManifest manifestWith(List<TafsirBook> books) =>
    TafsirManifest(schemaVersion: 1, datasetVersion: '1.0.0', books: books);

TafsirBook book({
  String id = 'test-tafsir',
  String version = '1.0.0',
  String language = 'ar',
  int order = 1,
  String? overridesSha,
}) => TafsirBook.fromJson(
  bookJson(
    id: id,
    version: version,
    language: language,
    overridesSha: overridesSha,
  ).cast<String, dynamic>()..['order'] = order,
);
