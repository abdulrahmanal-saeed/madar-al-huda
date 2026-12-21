import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_cache_memory.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_source.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/data/tajweed_palette.dart';

Uint8List _validFont() {
  final bytes = Uint8List(64);
  final data = ByteData.sublistView(bytes);
  data.setUint32(0, 0x00010000);
  data.setUint16(4, 1);
  bytes.setRange(12, 16, 'head'.codeUnits);
  data.setUint32(20, 28);
  data.setUint32(24, 4);
  return bytes;
}

Map<String, dynamic> _page(int page) => {
  'edition': MushafSource.tajweed.id,
  'page': page,
  'verses': [
    {
      'key': '1:1',
      'words': [
        [1, 'ﱁ'],
        [2, 'ﱂ'],
      ],
    },
  ],
};

void main() {
  test('Tanzil is no longer offered; a saved Tanzil choice opens Tajweed', () {
    expect(MushafSource.selectable, [
      MushafSource.tajweed,
      MushafSource.madinah,
    ]);
    final container = ProviderContainer(
      overrides: [
        keyValueStoreProvider.overrideWithValue(
          InMemoryKeyValueStore({MushafSourceController.key: 'tanzil'}),
        ),
      ],
    );
    addTearDown(container.dispose);
    expect(container.read(mushafSourceProvider), MushafSource.tajweed);
    expect(container.read(tajweedColorsProvider), isFalse);
  });

  test('a page fetched once is read from the device afterwards', () async {
    var requests = 0;
    final client = MockClient((request) async {
      requests++;
      if (request.url.host == 'verses.quran.foundation') {
        return http.Response.bytes(_validFont(), 200);
      }
      return http.Response.bytes(utf8.encode(jsonEncode(_page(3))), 200);
    });
    final cache = MemoryMushafCache();
    final files = MushafFiles(
      cache,
      QuranApi(client, 'https://example.test', 'key'),
      client,
    );
    expect(await files.save(MushafSource.tajweed, 3), isTrue);
    expect(requests, 2);
    expect(await files.savedPages(MushafSource.tajweed), 1);

    // Offline: the same files come from the device.
    final offline = MushafFiles(
      cache,
      QuranApi(
        MockClient((_) async => throw http.ClientException('offline')),
        'https://example.test',
        'key',
      ),
      MockClient((_) async => throw http.ClientException('offline')),
    );
    final data = await offline.pageData(MushafSource.tajweed, 3);
    expect(parseQcfGlyphs(data, MushafSource.tajweed, 3), {'1:1': 'ﱁ ﱂ'});
    expect(await offline.pageFont(MushafSource.tajweed, 3), hasLength(64));
    // A page never opened is not there.
    expect(await offline.save(MushafSource.tajweed, 4), isFalse);

    await files.remove(MushafSource.tajweed);
    expect(await files.savedPages(MushafSource.tajweed), 0);
  });

  test('page data for another page or edition is rejected', () {
    expect(
      () => parseQcfGlyphs(_page(3), MushafSource.tajweed, 4),
      throwsFormatException,
    );
    expect(
      () => parseQcfGlyphs(_page(3), MushafSource.madinah, 3),
      throwsFormatException,
    );
  });

  test('the plain palette is chosen only when the font has it', () {
    // A font with two palettes has no plain (no-tajweed) palette.
    final font = ByteData(96)
      ..setUint16(4, 2)
      ..setUint32(12, 0x4350414c)
      ..setUint32(20, 44)
      ..setUint32(24, 32)
      ..setUint32(28, 0x68656164)
      ..setUint32(36, 76)
      ..setUint32(40, 20)
      ..setUint16(46, 2)
      ..setUint16(48, 2)
      ..setUint16(50, 4)
      ..setUint32(52, 16)
      ..setUint16(58, 2);
    final bytes = font.buffer.asUint8List();
    expect(qcfWithPalette(bytes, QcfPalette.light).getUint16(56), 0);
    expect(qcfWithPalette(bytes, QcfPalette.dark).getUint16(56), 2);
    expect(
      () => qcfWithPalette(bytes, QcfPalette.plainLight),
      throwsFormatException,
    );
    expect(Uint8List.fromList(bytes), bytes);
  });
}
