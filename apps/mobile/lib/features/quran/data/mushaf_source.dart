import 'dart:async';
import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

import '../../../core/storage/storage_providers.dart';
import 'mushaf_cache.dart';
import 'quran_services.dart';
import 'tajweed_palette.dart';

/// Mushaf page layouts. Tanzil is the text bundled with the app: it is no
/// longer offered in the list, but still draws a page that is not on the
/// device yet while there is no connection, so the Mushaf never opens empty.
enum MushafSource {
  tanzil(0, 'Tanzil', 'تنزيل'),
  madinah(1, 'Madinah Mushaf', 'مصحف المدينة'),
  tajweed(19, 'Tajweed Mushaf', 'مصحف التجويد');

  const MushafSource(this.id, this.en, this.ar);
  final int id;
  final String en;
  final String ar;

  /// The editions offered in the reading settings, the default first.
  static const selectable = [tajweed, madinah];

  /// Where this edition's pages are kept on the device.
  String get folder => name;
}

/// Pages in each printed Mushaf.
const mushafPageCount = 604;

final mushafSourceProvider =
    NotifierProvider<MushafSourceController, MushafSource>(
      MushafSourceController.new,
    );

class MushafSourceController extends Notifier<MushafSource> {
  static const key = 'quran.mushafSource.v1';
  Future<void> _pending = Future.value();

  @override
  MushafSource build() {
    final selected = ref.watch(keyValueStoreProvider).getString(key);
    // A saved Tanzil choice, from before it left the list, opens Tajweed.
    return MushafSource.selectable
            .where((source) => source.name == selected)
            .firstOrNull ??
        MushafSource.selectable.first;
  }

  Future<void> select(MushafSource value) {
    state = value;
    final store = ref.read(keyValueStoreProvider);
    final write = _pending.then((_) => store.setString(key, value.name));
    _pending = write.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return write;
  }
}

/// Whether the Tajweed Mushaf shows its tajweed colors. Off by default: the
/// text is then plain, with only the verse markers in color.
final tajweedColorsProvider = NotifierProvider<TajweedColors, bool>(
  TajweedColors.new,
);

class TajweedColors extends Notifier<bool> {
  static const key = 'quran.tajweedColors.v1';

  @override
  bool build() => ref.watch(keyValueStoreProvider).getBool(key) ?? false;

  Future<void> select(bool value) async {
    state = value;
    await ref.read(keyValueStoreProvider).setBool(key, value: value);
  }
}

typedef _PageFonts = ({String light, String? dark});
typedef QcfPage = ({_PageFonts fonts, Map<String, String> glyphs});

/// One page of a printed edition: the glyph codes of its verses and the
/// page's own fonts. Read from the device when saved there, otherwise
/// downloaded and saved for next time.
final qcfPageProvider = FutureProvider.autoDispose
    .family<QcfPage, ({MushafSource source, int page, bool colors})>((
      ref,
      request,
    ) async {
      final (:source, :page, :colors) = request;
      final files = ref.read(mushafFilesProvider);
      final glyphs = parseQcfGlyphs(
        await files.pageData(source, page),
        source,
        page,
      );
      final fonts = await ref
          .read(_mushafFontsProvider)
          .load(source, page, colors: colors, bytes: files.pageFont);
      return (fonts: fonts, glyphs: glyphs);
    });

/// The verse glyphs of a page from the Quran service's answer.
Map<String, String> parseQcfGlyphs(
  Map<String, dynamic> data,
  MushafSource source,
  int page,
) {
  if (data['edition'] != source.id || data['page'] != page) {
    throw const FormatException('Mushaf identity mismatch');
  }
  final glyphs = <String, String>{};
  for (final raw in data['verses'] as List) {
    final verse = raw as Map;
    final key = verse['key'] as String;
    final words = verse['words'] as List;
    final glyph = words.map((word) => (word as List)[1] as String).join(' ');
    if (glyph.isEmpty || glyphs.containsKey(key)) {
      throw const FormatException('Unexpected Mushaf glyphs');
    }
    glyphs[key] = glyph;
  }
  return glyphs;
}

final mushafFilesProvider = Provider<MushafFiles>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  return MushafFiles(
    ref.watch(mushafCacheProvider),
    ref.watch(quranApiProvider),
    client,
  );
});

/// Page data and page fonts, from the device first, else the network (and
/// then kept on the device).
class MushafFiles {
  MushafFiles(this.cache, this.api, this.client);

  final MushafCache cache;
  final QuranApi api;
  final http.Client client;

  static String dataName(MushafSource source, int page) =>
      '${source.folder}/p$page.json';
  static String fontName(MushafSource source, int page) =>
      '${source.folder}/p$page.ttf';

  Future<Map<String, dynamic>> pageData(MushafSource source, int page) async {
    final saved = await cache.read(dataName(source, page));
    if (saved != null) {
      try {
        final data = jsonDecode(utf8.decode(saved)) as Map<String, dynamic>;
        parseQcfGlyphs(data, source, page);
        return data;
      } on Object {
        // A damaged copy is downloaded again.
      }
    }
    final data = await api.mushafPage(source.id, page);
    parseQcfGlyphs(data, source, page);
    await _keep(dataName(source, page), utf8.encode(jsonEncode(data)));
    return data;
  }

  Future<Uint8List> pageFont(MushafSource source, int page) async {
    final saved = await cache.read(fontName(source, page));
    if (saved != null && saved.length > 12) return saved;
    final version = source == MushafSource.tajweed ? 'v4/colrv1' : 'v2';
    final response = await client
        .get(
          Uri.https(
            'verses.quran.foundation',
            '/fonts/quran/hafs/$version/ttf/p$page.ttf',
          ),
        )
        .timeout(const Duration(seconds: 20));
    if (response.statusCode != 200 ||
        response.bodyBytes.length > 1024 * 1024 ||
        response.bodyBytes.isEmpty) {
      throw const FormatException('Quran Foundation font unavailable');
    }
    await _keep(fontName(source, page), response.bodyBytes);
    return response.bodyBytes;
  }

  /// Saves both files of a page; false when either could not be fetched.
  Future<bool> save(MushafSource source, int page) async {
    try {
      await pageData(source, page);
      await pageFont(source, page);
      return true;
    } on Object {
      return false;
    }
  }

  /// Pages with both files on the device.
  Future<int> savedPages(MushafSource source) async =>
      (await cache.count('${source.folder}/')) ~/ 2;

  Future<int> savedBytes(MushafSource source) =>
      cache.size('${source.folder}/');

  Future<void> remove(MushafSource source) => cache.clear('${source.folder}/');

  Future<void> _keep(String name, Uint8List bytes) async {
    try {
      await cache.write(name, bytes);
    } on Object {
      // Reading continues from the network when storage is full or absent.
    }
  }
}

final _mushafFontsProvider = Provider<_MushafFonts>((_) => _MushafFonts());

class _MushafFonts {
  final _loaded = <String, Future<_PageFonts>>{};

  Future<_PageFonts> load(
    MushafSource source,
    int page, {
    required bool colors,
    required Future<Uint8List> Function(MushafSource, int) bytes,
  }) {
    final plain = source == MushafSource.tajweed && !colors;
    final family = 'QCF-${source.name}-$page${plain ? '-plain' : ''}';
    return _loaded[family] ??= _load(source, page, family, plain, bytes)
        .onError((error, stack) {
          _loaded.remove(family);
          Error.throwWithStackTrace(
            error ?? StateError('Font loading failed'),
            stack,
          );
        });
  }

  Future<_PageFonts> _load(
    MushafSource source,
    int page,
    String family,
    bool plain,
    Future<Uint8List> Function(MushafSource, int) bytes,
  ) async {
    final font = await bytes(source, page);
    if (source != MushafSource.tajweed) {
      final loader = FontLoader(family)
        ..addFont(Future.value(ByteData.sublistView(font)));
      await loader.load();
      return (light: family, dark: null);
    }
    final light = FontLoader(family)
      ..addFont(
        Future.value(
          plain
              ? qcfWithPalette(font, QcfPalette.plainLight)
              : ByteData.sublistView(font),
        ),
      );
    await light.load();
    final darkFamily = '$family-dark';
    final dark = FontLoader(darkFamily)
      ..addFont(
        Future.value(
          qcfWithPalette(font, plain ? QcfPalette.plainDark : QcfPalette.dark),
        ),
      );
    await dark.load();
    return (light: family, dark: darkFamily);
  }
}

/// Progress of a full download of one edition.
typedef MushafDownload = ({
  MushafSource source,
  int saved,
  bool running,
  bool failed,
});

final mushafDownloadProvider =
    NotifierProvider<MushafDownloader, Map<MushafSource, MushafDownload>>(
      MushafDownloader.new,
    );

/// Saves every page of an edition on the device, a few at a time, skipping
/// those already there. Can be stopped and resumed.
class MushafDownloader extends Notifier<Map<MushafSource, MushafDownload>> {
  final _stop = <MushafSource>{};

  @override
  Map<MushafSource, MushafDownload> build() => const {};

  /// Reads how many pages of [source] are on the device.
  Future<void> refresh(MushafSource source) async {
    final int saved;
    try {
      saved = await ref.read(mushafFilesProvider).savedPages(source);
    } on Object {
      return;
    }
    if (!ref.mounted) return;
    final current = state[source];
    state = {
      ...state,
      source: (
        source: source,
        saved: saved,
        running: current?.running ?? false,
        failed: current?.failed ?? false,
      ),
    };
  }

  bool running(MushafSource source) => state[source]?.running ?? false;

  Future<void> start(MushafSource source) async {
    if (running(source)) return;
    _stop.remove(source);
    final files = ref.read(mushafFilesProvider);
    var saved = await files.savedPages(source);
    void publish({required bool running, bool failed = false}) {
      state = {
        ...state,
        source: (
          source: source,
          saved: saved,
          running: running,
          failed: failed,
        ),
      };
    }

    publish(running: true);
    var failures = 0;
    var next = 1;
    Future<void> worker() async {
      while (next <= mushafPageCount && !_stop.contains(source)) {
        final page = next++;
        final had =
            await files.cache.read(MushafFiles.fontName(source, page)) !=
                null &&
            await files.cache.read(MushafFiles.dataName(source, page)) != null;
        if (had) continue;
        if (await files.save(source, page)) {
          saved++;
          if (saved % 8 == 0) publish(running: true);
        } else if (++failures > 12) {
          // Offline or the service is down: stop and let the user retry.
          _stop.add(source);
        }
      }
    }

    await Future.wait([for (var i = 0; i < 3; i++) worker()]);
    saved = await files.savedPages(source);
    publish(running: false, failed: failures > 12);
  }

  void stop(MushafSource source) => _stop.add(source);

  Future<void> remove(MushafSource source) async {
    stop(source);
    await ref.read(mushafFilesProvider).remove(source);
    await refresh(source);
  }
}
