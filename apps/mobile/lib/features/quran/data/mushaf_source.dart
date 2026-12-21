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

/// Bounded SFNT/TTF structure check for a page font. Rejects empty,
/// truncated, non-font and malformed table-directory bytes before they can
/// be treated as a completed download. Real fonts stay well inside limits.
bool isValidMushafFont(Uint8List bytes) {
  if (bytes.length < 12 || bytes.length > 1024 * 1024) return false;
  final data = ByteData.sublistView(bytes);
  final version = data.getUint32(0);
  const trueType = 0x00010000;
  const openTypeCff = 0x4F54544F; // OTTO
  const appleTrue = 0x74727565; // true
  const typeOne = 0x74797031; // typ1
  if (version != trueType &&
      version != openTypeCff &&
      version != appleTrue &&
      version != typeOne) {
    return false;
  }
  final tables = data.getUint16(4);
  if (tables < 1 || tables > 128) return false;
  final directoryEnd = 12 + tables * 16;
  if (directoryEnd > bytes.length) return false;
  var nonEmptyTables = 0;
  for (var i = 0; i < tables; i++) {
    final record = 12 + i * 16;
    final offset = data.getUint32(record + 8);
    final length = data.getUint32(record + 12);
    if (offset < directoryEnd || offset > bytes.length) return false;
    if (length > bytes.length - offset) return false;
    if (length > 0) nonEmptyTables++;
  }
  return nonEmptyTables > 0;
}

final mushafFilesProvider = Provider<MushafFiles>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  final files = MushafFiles(
    ref.watch(mushafCacheProvider),
    ref.watch(quranApiProvider),
    client,
  );
  ref.onDispose(files.dispose);
  return files;
});

typedef MushafDelay = Future<void> Function(Duration duration);

/// Page data and page fonts, from the device first, else the network (and
/// then kept on the device). Only complete, valid pairs count as saved.
class MushafFiles {
  MushafFiles(
    this.cache,
    this.api,
    this.client, {
    MushafDelay? delay,
    int maxAttempts = 4,
  }) : _customDelay = delay,
       _maxAttempts = maxAttempts < 1 ? 1 : maxAttempts;

  final MushafCache cache;
  final QuranApi api;
  final http.Client client;
  final MushafDelay? _customDelay;
  final int _maxAttempts;
  final Map<Timer, Completer<void>> _pendingDelays = {};
  bool _disposed = false;

  static const _maxFontBytes = 1024 * 1024;
  static const _maxRetryAfter = Duration(minutes: 5);

  /// Cancels pending retry delays so a disposed screen never leaves timers
  /// running or retries against a closed client.
  void dispose() {
    _disposed = true;
    final pending = _pendingDelays.entries.toList();
    _pendingDelays.clear();
    for (final entry in pending) {
      entry.key.cancel();
      if (!entry.value.isCompleted) entry.value.complete();
    }
  }

  Future<void> _delay(Duration wait) {
    final custom = _customDelay;
    if (custom != null) return custom(wait);
    if (_disposed) return Future<void>.error(StateError('MushafFiles disposed'));
    final completer = Completer<void>();
    late final Timer timer;
    timer = Timer(wait, () {
      _pendingDelays.remove(timer);
      if (!completer.isCompleted) completer.complete();
    });
    _pendingDelays[timer] = completer;
    return completer.future;
  }

  static String dataName(MushafSource source, int page) =>
      '${source.folder}/p$page.json';
  static String fontName(MushafSource source, int page) =>
      '${source.folder}/p$page.ttf';

  Future<T> _withRetry<T>(Future<T> Function() request) async {
    Object? last;
    for (var attempt = 0; attempt < _maxAttempts; attempt++) {
      if (_disposed) throw StateError('MushafFiles disposed');
      try {
        return await request();
      } on MushafHttpException catch (error) {
        last = error;
        final retryable = error.statusCode == 429 || error.statusCode >= 500;
        if (!retryable || attempt + 1 >= _maxAttempts) rethrow;
        final wait = error.statusCode == 429
            ? error.retryAfter ?? const Duration(seconds: 1)
            : Duration(milliseconds: 250 * (1 << attempt));
        await _delay(wait > _maxRetryAfter ? _maxRetryAfter : wait);
        if (_disposed) throw StateError('MushafFiles disposed');
      } on FormatException {
        rethrow;
      } on StateError {
        rethrow;
      } on Object catch (error) {
        last = error;
        if (attempt + 1 >= _maxAttempts) rethrow;
        await _delay(Duration(milliseconds: 250 * (1 << attempt)));
        if (_disposed) throw StateError('MushafFiles disposed');
      }
    }
    throw last!;
  }

  Future<Map<String, dynamic>> pageData(MushafSource source, int page) async {
    final saved = await cache.read(dataName(source, page));
    if (saved != null) {
      try {
        final decoded = jsonDecode(utf8.decode(saved));
        if (decoded is! Map<String, dynamic>) {
          throw const FormatException('Unexpected Mushaf page JSON');
        }
        parseQcfGlyphs(decoded, source, page);
        return decoded;
      } on Object {
        // A damaged copy is downloaded again.
      }
    }
    final data = await _withRetry(
      () => api.mushafPage(source.id, page),
    );
    parseQcfGlyphs(data, source, page);
    await _keep(dataName(source, page), utf8.encode(jsonEncode(data)));
    return data;
  }

  Future<Uint8List> pageFont(MushafSource source, int page) async {
    final saved = await cache.read(fontName(source, page));
    if (saved != null && isValidMushafFont(saved)) return saved;
    final version = source == MushafSource.tajweed ? 'v4/colrv1' : 'v2';
    final uri = Uri.https(
      'verses.quran.foundation',
      '/fonts/quran/hafs/$version/ttf/p$page.ttf',
    );
    final bytes = await _withRetry(() async {
      final response = await client
          .get(uri)
          .timeout(const Duration(seconds: 20));
      if (response.statusCode != 200) {
        throw MushafHttpException(
          response.statusCode,
          retryAfter: parseRetryAfterHeader(
            response.headers['retry-after'],
          ),
          uri: uri,
        );
      }
      final body = response.bodyBytes;
      if (body.length > _maxFontBytes ||
          body.isEmpty ||
          !isValidMushafFont(body)) {
        throw const FormatException('Quran Foundation font unavailable');
      }
      return body;
    });
    await _keep(fontName(source, page), bytes);
    return bytes;
  }

  /// True only when both the page JSON and its TTF are present and valid.
  Future<bool> isComplete(MushafSource source, int page) async {
    final raw = await cache.read(dataName(source, page));
    if (raw == null) return false;
    try {
      final decoded = jsonDecode(utf8.decode(raw));
      if (decoded is! Map<String, dynamic>) return false;
      parseQcfGlyphs(decoded, source, page);
    } on Object {
      return false;
    }
    final font = await cache.read(fontName(source, page));
    return font != null && isValidMushafFont(font);
  }

  /// Saves both files of a page; false when either could not be fetched.
  Future<bool> save(MushafSource source, int page) async {
    try {
      await pageData(source, page);
      await pageFont(source, page);
      return await isComplete(source, page);
    } on Object {
      return false;
    }
  }

  /// Pages with both required files complete and valid on the device.
  Future<int> savedPages(MushafSource source) async {
    var complete = 0;
    for (var page = 1; page <= mushafPageCount; page++) {
      if (await isComplete(source, page)) complete++;
    }
    return complete;
  }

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
        if (await files.isComplete(source, page)) continue;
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
