import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/hadith/data/hadeeth_enc.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';

import 'fixtures.dart';

/// M4-12 (REQ-038): the hadith comes from the sources the owner chose, in
/// their order, and an ineligible text never stands in for one. All texts
/// here are placeholders.
void main() {
  late Directory folder;
  late HadithContentStore content;
  late List<String> asked;
  late Future<http.Response> Function() answer;

  http.Response live(String text) => http.Response(
    jsonEncode({'id': '5913', 'title': 'live', 'hadeeth': text}),
    200,
  );

  HadeethEnc publisher() => HadeethEnc(
    MockClient((request) {
      asked.add(request.url.host);
      return answer();
    }),
    () async => folder,
  );

  LocalFirstHadithRepository chosen(HadithProviders? providers) =>
      LocalFirstHadithRepository(
        local: content,
        legacy: publisher(),
        providers: providers,
      );

  Future<String> read(HadithProviders? providers, [String id = '5913']) async =>
      (await chosen(providers).detail(language: 'en', legacyId: id)).text;

  setUp(() async {
    asked = [];
    answer = () async => live('from the publisher');
    folder = await Directory.systemTemp.createTemp('hadith-providers');
    content = await HadithContentStore.open(
      testDatabaseFactory(),
      '${folder.path}/content.sqlite',
    );
    await content.install(
      HadithPackage.parse(
        testPackage(hadiths: [testHadith('hadeethenc:5913', legacyId: '5913')]),
      ),
      sha256: 'x',
      bytes: 1,
    );
  });

  tearDown(() async {
    await content.close();
    await folder.delete(recursive: true);
  });

  const archiveOnly = (
    first: HadithProvider.archive,
    second: null,
    saved: false,
  );
  const publisherFirst = (
    first: HadithProvider.hadeethEnc,
    second: HadithProvider.archive,
    saved: true,
  );
  const publisherOnly = (
    first: HadithProvider.hadeethEnc,
    second: null,
    saved: true,
  );
  const publisherWithoutCopy = (
    first: HadithProvider.hadeethEnc,
    second: null,
    saved: false,
  );

  test('nothing chosen: the installed record, as before', () async {
    expect(await read(null), 'Test text');
    expect(asked, isEmpty);
  });

  test('the archive alone never asks the publisher', () async {
    expect(await read(archiveOnly), 'Test text');
    await expectLater(read(archiveOnly, '1'), throwsStateError);
    expect(asked, isEmpty);
  });

  test('the publisher first, then the archive when it is down', () async {
    expect(await read(publisherFirst), 'from the publisher');
    answer = () async => http.Response('down', 503);
    expect(await read(publisherFirst), 'Test text');
  });

  test('a saved copy stands in only when the owner allows it', () async {
    await content.remove('test-book');
    expect(await read(publisherOnly), 'from the publisher');
    answer = () async => throw const SocketException('offline');
    expect(await read(publisherOnly), 'from the publisher');
    await expectLater(
      read(publisherWithoutCopy),
      throwsA(isA<SocketException>()),
    );
  });

  test('what the publisher withdrew is not shown from the saved copy, now or later', () async {
    await content.remove('test-book');
    expect(await read(publisherOnly), 'from the publisher');
    answer = () async => http.Response('gone', 410);
    await expectLater(read(publisherOnly), throwsA(isA<HadithWithdrawn>()));
    // The copy is gone too: being offline afterwards does not bring it back.
    answer = () async => throw const SocketException('offline');
    await expectLater(read(publisherOnly), throwsA(isA<SocketException>()));
  });

  test('an answer for another hadith is refused', () async {
    await content.remove('test-book');
    answer = () async => http.Response(
      jsonEncode({'id': '7', 'title': 'x', 'hadeeth': 'another'}),
      200,
    );
    await expectLater(read(publisherWithoutCopy), throwsFormatException);
  });
}
