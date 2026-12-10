import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/tafsir_journey/data/journey_offline_io.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_content.dart';

void main() {
  test('private drafts cannot be written and licensed text expires', () async {
    final directory = await Directory.systemTemp.createTemp('journey-');
    addTearDown(() => directory.delete(recursive: true));
    var now = DateTime.utc(2026, 12, 10);
    final store = JourneyDeviceFiles(
      () async => directory,
      MockClient((request) => throw StateError('No network request expected')),
      now: () => now,
    );
    final approved = {
      'id': 'QTJ-001',
      'visibility': 'published',
      'editorial': 'approved',
      'rights': 'cleared',
      'offlineLicensed': true,
    };
    expect(
      () => store.save(
        1,
        jsonEncode({...approved, 'visibility': 'private_staging'}),
      ),
      throwsFormatException,
    );
    final body = jsonEncode(approved);
    await store.save(1, body);
    expect(await store.read(1), body);
    now = now.add(const Duration(days: 8));
    expect(await store.read(1), isNull);
  });

  test('only licensed media with the declared size and checksum is stored', () async {
    final directory = await Directory.systemTemp.createTemp('journey-');
    addTearDown(() => directory.delete(recursive: true));
    final bytes = utf8.encode('Audio fixture');
    final digest = sha256.convert(bytes).toString();
    var payload = bytes;
    final store = JourneyDeviceFiles(
      () async => directory,
      MockClient(
        (request) async => http.Response.bytes(
          payload,
          200,
          headers: {'content-type': 'audio/mpeg'},
        ),
      ),
    );
    JourneyMedia media(bool licensed) => JourneyMedia(
      title: 'Fixture',
      url: Uri.parse(
        'https://quran.abdulrahmanalsaeed.com/tafsir-journey-media/sample.mp3',
      ),
      language: 'en',
      video: false,
      bytes: bytes.length,
      digest: digest,
      offlineLicensed: licensed,
    );
    await expectLater(store.saveMedia(media(false)), throwsFormatException);
    payload = utf8.encode('Other fixture');
    await expectLater(store.saveMedia(media(true)), throwsFormatException);
    expect(await store.mediaFile(media(true)), isNull);
    payload = bytes;
    await store.saveMedia(media(true));
    expect(await store.mediaFile(media(true)), isNotNull);
    await store.removeMedia(media(true));
    expect(await store.mediaFile(media(true)), isNull);
  });
}
