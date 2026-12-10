import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/tafsir/data/tafsir_repository.dart';
import 'package:madar_al_huda/features/tafsir/domain/tafsir_models.dart';

void main() {
  const book = 'ar-ibn-kathir';

  test('the web engine reads the site response shape', () async {
    late Uri requested;
    final client = MockClient((request) async {
      requested = request.url;
      return http.Response(
        jsonEncode({
          'book': book,
          'ayah': '2:255',
          'group': '2:255',
          'from': '2:255',
          'to': '2:255',
          'ayahs': ['2:255'],
          'text': '<p>نص</p>',
          'edited': false,
          'version': '1.0.0',
          'language': 'ar',
          'direction': 'rtl',
          'name': {'ar': 'تفسير', 'en': 'Tafsir'},
          'author': {'ar': 'مؤلف', 'en': 'Author'},
          'source': 'QUL',
          'source_url': 'https://qul.tarteel.ai/resources/tafsir',
          'licence': 'x',
        }),
        200,
        headers: {'content-type': 'application/json; charset=utf-8'},
      );
    });
    addTearDown(client.close);
    final engine = RemoteTafsirEngine(
      client: client,
      base: Uri.parse('https://madar.test/admin/'),
    );
    final entry = await engine.entry(book, const TafsirAyah(2, 255));
    expect(entry, isNotNull);
    expect(entry!.text, '<p>نص</p>');
    expect(entry.name('en'), 'Tafsir');
    expect(requested.queryParameters, {
      'feed': 'tafsir',
      'book': book,
      'ayah': '2:255',
    });
  });

  test('a missing verse is null, a server error is not', () async {
    final missing = RemoteTafsirEngine(
      client: MockClient((_) async => http.Response('{}', 404)),
      base: Uri.parse('https://madar.test/admin/'),
    );
    expect(await missing.entry(book, const TafsirAyah(1, 1)), isNull);

    final broken = RemoteTafsirEngine(
      client: MockClient((_) async => http.Response('oops', 503)),
      base: Uri.parse('https://madar.test/admin/'),
    );
    expect(
      () => broken.entry(book, const TafsirAyah(1, 1)),
      throwsA(isA<TafsirException>()),
    );
  });

  test('search parses the site response', () async {
    final client = MockClient((request) async {
      expect(request.url.queryParameters['feed'], 'tafsir-search');
      return http.Response(
        jsonEncode({
          'book': book,
          'term': 'رحمة',
          'total': 1,
          'hits': [
            {
              'ayah': '7:156',
              'from': '7:156',
              'to': '7:156',
              'ayahs': '7:156',
              'excerpt': '…رحمة…',
            },
          ],
        }),
        200,
        headers: {'content-type': 'application/json; charset=utf-8'},
      );
    });
    addTearDown(client.close);
    final engine = RemoteTafsirEngine(
      client: client,
      base: Uri.parse('https://madar.test/admin/'),
    );
    final page = await engine.search(book, 'رحمة');
    expect(page.total, 1);
    expect(page.hits.single.ayah, '7:156');
  });
}
