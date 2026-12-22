import 'dart:async';
import 'dart:convert';

import 'package:crypto/crypto.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

import '../../../core/storage/key_value_store.dart';
import '../../../core/storage/storage_providers.dart';
import 'hosted_mushaf.dart';
import 'mushaf_cache.dart';
import 'mushaf_edition.dart';
import 'quran_services.dart';
import 'tajweed_palette.dart';

/// Mushaf page layouts. Tanzil is the text bundled with the app: it is no
/// longer offered in the list, but still draws a page that is not on the
/// device yet while there is no connection, so the Mushaf never opens empty.
///
/// The installed editions are constants whose names and folders are stored on
/// devices and never change; the owner can add others ([MushafSource.hosted])
/// from the dashboard without a new release.
@immutable
class MushafSource {
  const MushafSource._(this.id, this.name, this.en, this.ar) : hosted = null;

  MushafSource.hosted(HostedMushaf edition)
    : id = -1,
      name = '$hostedPrefix${edition.key}',
      en = edition.englishName,
      ar = edition.arabicName,
      hosted = edition;

  static const tanzil = MushafSource._(0, 'tanzil', 'Tanzil', 'تنزيل');
  static const madinah = MushafSource._(
    1,
    'madinah',
    'Madinah Mushaf',
    'مصحف المدينة',
  );
  static const tajweed = MushafSource._(
    19,
    'tajweed',
    'Tajweed Mushaf',
    'مصحف التجويد',
  );

  /// Names of added editions start with this, so none can take the name (or
  /// the folder) of an installed one.
  static const hostedPrefix = 'x.';

  /// The installed editions, the default first.
  static const selectable = [tajweed, madinah];

  /// The Quran service's edition number; -1 for an added edition.
  final int id;

  /// What a reader's choice is saved as.
  final String name;
  final String en;
  final String ar;

  /// Set for an edition added from the dashboard.
  final HostedMushaf? hosted;

  /// Where this edition's pages are kept on the device. Each version of an
  /// added edition has its own, so files of two versions never mix.
  String get folder => switch (hosted) {
    final edition? => '$name.${edition.version}',
    null => name,
  };

  int get pages => hosted?.pages ?? mushafPageCount;

  int get linesPerPage => hosted?.linesPerPage ?? 15;

  @override
  bool operator ==(Object other) =>
      other is MushafSource && other.name == name && other.hosted == hosted;

  @override
  int get hashCode => Object.hash(name, hosted);

  @override
  String toString() => 'MushafSource($folder)';
}

/// Pages in each installed Mushaf.
const mushafPageCount = 604;

final mushafSourceProvider =
    NotifierProvider<MushafSourceController, MushafSource>(
      MushafSourceController.new,
    );

/// The editions offered now, the default first: the installed ones the owner
/// has not stopped, then the added ones. Never empty.
final mushafCatalogProvider = Provider<List<MushafSource>>((ref) {
  final published = ref.watch(publishedMushafsProvider);
  final offered = [
    for (final source in MushafSource.selectable)
      if (!published.stopped.contains(source.name)) source,
    for (final edition in published.hosted) MushafSource.hosted(edition),
  ];
  return offered.isEmpty ? MushafSource.selectable : offered;
});

/// The edition the Mushaf opens in. The saved choice is never overwritten by
/// a withdrawal: a stopped edition shows the default until it is back.
class MushafSourceController extends Notifier<MushafSource> {
  static const key = 'quran.mushafSource.v1';

  /// The chosen added edition as it was published, so it opens before the
  /// library is read and without a connection. `full` marks a version that
  /// is wholly on the device: it stays open until a newer one is too.
  static const hostedKey = 'quran.mushafHosted.v1';
  Future<void> _pending = Future.value();

  @override
  MushafSource build() {
    final store = ref.watch(keyValueStoreProvider);
    final offered = ref.watch(mushafCatalogProvider);
    final selected = store.getString(key);
    final saved = _saved();
    if (saved != null && saved.source.name == selected) {
      if (!ref.watch(publishedMushafsProvider).known) return saved.source;
      final live = offered.where((s) => s.name == selected).firstOrNull;
      if (live != null) return saved.full ? saved.source : live;
    }
    // A saved Tanzil choice, from before it left the list, opens Tajweed.
    return offered.where((source) => source.name == selected).firstOrNull ??
        offered.first;
  }

  ({MushafSource source, bool full})? _saved() {
    try {
      final raw = ref.read(keyValueStoreProvider).getString(hostedKey);
      if (raw == null) return null;
      final json = jsonDecode(raw) as Map<String, Object?>;
      final edition = HostedMushaf.tryParse(json['edition']);
      return edition == null
          ? null
          : (source: MushafSource.hosted(edition), full: json['full'] == true);
    } on Object {
      return null;
    }
  }

  /// True when the reader's own choice is an edition that is stopped now.
  bool get choiceStopped {
    final selected = ref.read(keyValueStoreProvider).getString(key);
    return selected != null &&
        selected != MushafSource.tanzil.name &&
        selected != state.name;
  }

  Future<void> select(MushafSource value) async {
    state = value;
    await _write((store) async {
      if (value.hosted != null) await _saveHosted(store, value, full: false);
      await store.setString(key, value.name);
    });
    if (value.hosted != null) unawaited(_markIfWhole(value));
  }

  Future<void> _markIfWhole(MushafSource source) async {
    try {
      final files = ref.read(mushafFilesProvider);
      if (await files.savedPages(source) >= source.pages) {
        await downloaded(source);
      }
    } on Object {
      // The mark only decides which version opens; reading works without it.
    }
  }

  /// Called when every page of [source] is on the device, checked.
  Future<void> downloaded(MushafSource source) => _hostedChanged(source, true);

  /// Called when the files of [source] were removed from the device.
  Future<void> removed(MushafSource source) => _hostedChanged(source, false);

  Future<void> _hostedChanged(MushafSource source, bool full) async {
    if (source.hosted == null || !ref.mounted) return;
    final store = ref.read(keyValueStoreProvider);
    if (store.getString(key) != source.name) return;
    final previous = _saved();
    // Files of another version changed: the one in use is not affected.
    if (!full && previous?.source != source) return;
    await _write((store) => _saveHosted(store, source, full: full));
    if (!ref.mounted) return;
    ref.invalidateSelf();
    final old = previous?.source;
    if (full && old != null && old.name == source.name && old != source) {
      // The newer version is whole: the older one has nothing left to do.
      await ref.read(mushafFilesProvider).remove(old);
    }
  }

  Future<void> _saveHosted(
    KeyValueStore store,
    MushafSource source, {
    required bool full,
  }) => store.setString(
    hostedKey,
    jsonEncode({'edition': source.hosted!.toJson(), 'full': full}),
  );

  Future<void> _write(Future<void> Function(KeyValueStore store) work) {
    final store = ref.read(keyValueStoreProvider);
    final write = _pending.then((_) => work(store));
    _pending = write.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return write;
  }
}

/// The text divided into the pages of the chosen edition, and the edition
/// really shown: an added one whose index cannot be read yet (never opened,
/// and no connection) opens the default instead, with [unavailable] set.
typedef MushafReading = ({
  MushafEdition edition,
  MushafSource source,
  bool unavailable,
});

final mushafReadingProvider = FutureProvider<MushafReading>((ref) async {
  final source = ref.watch(mushafSourceProvider);
  final standard = await ref.watch(mushafEditionProvider.future);
  if (source.hosted == null) {
    return (edition: standard, source: source, unavailable: false);
  }
  try {
    final manifest = await ref.watch(mushafFilesProvider).manifest(source);
    return (
      edition: standard.withPageStarts(manifest.pageStarts),
      source: source,
      unavailable: false,
    );
  } on Object {
    return (
      edition: standard,
      source: MushafSource.selectable.first,
      unavailable: true,
    );
  }
});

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
typedef QcfPage = ({
  _PageFonts fonts,
  Map<String, String> glyphs,
  List<MushafLine> lines,
});

enum MushafLineType { text, surah, basmala }

/// One word on a printed line: the verse it belongs to and its glyphs.
typedef MushafWord = ({String verse, String glyph});

/// One printed line. [number] counts from 1 at the top of the page.
@immutable
class MushafLine {
  const MushafLine.text(this.number, this.words, {this.centered = false})
    : type = MushafLineType.text,
      surah = null;
  const MushafLine.surah(this.number, int this.surah)
    : type = MushafLineType.surah,
      centered = true,
      words = const [];
  const MushafLine.basmala(this.number)
    : type = MushafLineType.basmala,
      centered = true,
      surah = null,
      words = const [];

  final int number;
  final MushafLineType type;
  final List<MushafWord> words;
  final int? surah;

  /// Printed in the middle at its own width instead of filling the line.
  final bool centered;
}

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
      final data = parseMushafPage(
        await files.pageData(source, page),
        source,
        page,
      );
      final fonts = await ref
          .read(_mushafFontsProvider)
          .load(source, page, colors: colors, bytes: files.pageFont);
      return (fonts: fonts, glyphs: data.glyphs, lines: data.lines);
    });

typedef MushafPageData = ({Map<String, String> glyphs, List<MushafLine> lines});

/// The glyphs of a page by verse and by printed line, from the page data of
/// either kind of edition.
MushafPageData parseMushafPage(
  Map<String, dynamic> data,
  MushafSource source,
  int page,
) {
  if (source.hosted case final edition?) {
    return _parseHostedPage(data, edition, page);
  }
  final glyphs = parseQcfGlyphs(data, source, page);
  final lines = <int, List<MushafWord>>{};
  for (final raw in data['verses'] as List) {
    final verse = raw as Map;
    for (final word in verse['words'] as List) {
      final [number, glyph, ...] = word as List;
      if (number is! int || number < 1 || number > 20) {
        // Lines are only needed by the full-page mode, which then falls back.
        return (glyphs: glyphs, lines: const []);
      }
      (lines[number] ??= []).add((
        verse: verse['key'] as String,
        glyph: glyph as String,
      ));
    }
  }
  final numbers = lines.keys.toList()..sort();
  return (
    glyphs: glyphs,
    lines: [
      for (final number in numbers) MushafLine.text(number, lines[number]!),
    ],
  );
}

MushafPageData _parseHostedPage(
  Map<String, dynamic> data,
  HostedMushaf edition,
  int page,
) {
  if (data['protocol'] != hostedMushafProtocol ||
      data['edition'] != edition.key ||
      data['page'] != page) {
    throw const FormatException('Mushaf identity mismatch');
  }
  final words = <String, List<String>>{};
  final lines = <MushafLine>[];
  for (final raw in data['lines'] as List) {
    final line = raw as Map;
    final number = line['n'];
    if (number is! int || (lines.isNotEmpty && number <= lines.last.number)) {
      throw const FormatException('Mushaf line order');
    }
    switch (line['t']) {
      case 'surah':
        lines.add(MushafLine.surah(number, line['s'] as int));
      case 'basmala':
        lines.add(MushafLine.basmala(number));
      case 'text':
        final row = <MushafWord>[];
        for (final word in line['w'] as List) {
          final [verse as String, glyph as String] = word as List;
          if (glyph.isEmpty) throw const FormatException('Empty Mushaf glyph');
          row.add((verse: verse, glyph: glyph));
          (words[verse] ??= []).add(glyph);
        }
        lines.add(MushafLine.text(number, row, centered: line['c'] == true));
      default:
        throw const FormatException('Unknown Mushaf line');
    }
  }
  if (words.isEmpty) throw const FormatException('Mushaf page without verses');
  return (
    glyphs: {
      for (final entry in words.entries) entry.key: entry.value.join(' '),
    },
    lines: lines,
  );
}

/// The verse glyphs of a page from the Quran service's answer.
Map<String, String> parseQcfGlyphs(
  Map<String, dynamic> data,
  MushafSource source,
  int page,
) {
  if (source.hosted case final edition?) {
    return _parseHostedPage(data, edition, page).glyphs;
  }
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
    if (_disposed) {
      return Future<void>.error(StateError('MushafFiles disposed'));
    }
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

  static String manifestName(MushafSource source) =>
      '${source.folder}/manifest.json';

  final _manifests = <MushafSource, Future<MushafManifest>>{};

  /// The index of an added edition: the saved copy when it is the published
  /// one, else downloaded and checked against the published hash.
  Future<MushafManifest> manifest(MushafSource source) =>
      _manifests[source] ??= _manifest(source).onError((error, stack) {
        _manifests.remove(source);
        Error.throwWithStackTrace(
          error ?? StateError('Mushaf manifest unavailable'),
          stack,
        );
      });

  Future<MushafManifest> _manifest(MushafSource source) async {
    final edition = source.hosted!;
    final saved = await cache.read(manifestName(source));
    if (saved != null && _hashOf(saved) == edition.manifestSha256) {
      return MushafManifest.parse(saved, edition);
    }
    final bytes = await _hostedFile(
      edition.manifestUrl(),
      edition.manifestSha256,
    );
    final parsed = MushafManifest.parse(bytes, edition);
    await _keep(manifestName(source), bytes);
    return parsed;
  }

  static String _hashOf(Uint8List bytes) => sha256.convert(bytes).toString();

  /// Downloads one file of an added edition; anything but the exact bytes
  /// the owner published is refused before it is kept or shown.
  Future<Uint8List> _hostedFile(Uri uri, String hash) => _withRetry(() async {
    final response = await client.get(uri).timeout(const Duration(seconds: 20));
    if (response.statusCode != 200) {
      throw MushafHttpException(
        response.statusCode,
        retryAfter: parseRetryAfterHeader(response.headers['retry-after']),
        uri: uri,
      );
    }
    final body = response.bodyBytes;
    if (_hashOf(body) != hash) {
      throw const FormatException('Mushaf file does not match its hash');
    }
    return body;
  });

  /// A saved file of an added edition, only when it is byte for byte the
  /// published one.
  Future<Uint8List?> _savedHosted(String name, MushafFileEntry entry) async {
    final saved = await cache.read(name);
    return saved != null &&
            saved.length == entry.bytes &&
            _hashOf(saved) == entry.sha256
        ? saved
        : null;
  }

  Future<Uint8List> _hostedPart(
    MushafSource source,
    int page, {
    required bool font,
  }) async {
    final index = await manifest(source);
    final entry = font ? index.font(page) : index.data(page);
    final name = font ? fontName(source, page) : dataName(source, page);
    final saved = await _savedHosted(name, entry);
    if (saved != null) return saved;
    final bytes = await _hostedFile(
      source.hosted!.fileUrl(page, font: font),
      entry.sha256,
    );
    if (font && !isValidMushafFont(bytes)) {
      throw const FormatException('Mushaf font unavailable');
    }
    await _keep(name, bytes);
    return bytes;
  }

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
    if (source.hosted != null) {
      final data = jsonDecode(
        utf8.decode(await _hostedPart(source, page, font: false)),
      );
      if (data is! Map<String, dynamic>) {
        throw const FormatException('Unexpected Mushaf page JSON');
      }
      parseMushafPage(data, source, page);
      return data;
    }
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
    final data = await _withRetry(() => api.mushafPage(source.id, page));
    parseQcfGlyphs(data, source, page);
    await _keep(dataName(source, page), utf8.encode(jsonEncode(data)));
    return data;
  }

  Future<Uint8List> pageFont(MushafSource source, int page) async {
    if (source.hosted != null) return _hostedPart(source, page, font: true);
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
          retryAfter: parseRetryAfterHeader(response.headers['retry-after']),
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
    if (source.hosted != null) {
      final MushafManifest index;
      try {
        index = await manifest(source);
      } on Object {
        return false;
      }
      return await _savedHosted(dataName(source, page), index.data(page)) !=
              null &&
          await _savedHosted(fontName(source, page), index.font(page)) != null;
    }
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
    if (source.hosted case final edition?) {
      // Nothing opened yet: do not fetch an index only to count to zero.
      final index = await cache.read(manifestName(source));
      if (index == null || _hashOf(index) != edition.manifestSha256) return 0;
    }
    var complete = 0;
    for (var page = 1; page <= source.pages; page++) {
      if (await isComplete(source, page)) complete++;
    }
    return complete;
  }

  Future<int> savedBytes(MushafSource source) =>
      cache.size('${source.folder}/');

  Future<void> remove(MushafSource source) async {
    unawaited(_manifests.remove(source));
    await cache.clear('${source.folder}/');
  }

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
    final family = 'QCF-${source.folder}-$page${plain ? '-plain' : ''}';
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
  final _automatic = <MushafSource>{};
  final _declined = <MushafSource>{};

  @override
  Map<MushafSource, MushafDownload> build() => const {};

  /// Reads how many pages of [source] are on the device.
  Future<void> refresh(MushafSource source) async {
    int saved;
    try {
      saved = await ref.read(mushafFilesProvider).savedPages(source);
    } on Object {
      // Unreadable storage counts as nothing saved, so it can be downloaded.
      saved = state[source]?.saved ?? 0;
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

  /// Whether the running download of [source] is the background one, which
  /// the user did not ask for.
  bool automatic(MushafSource source) => _automatic.contains(source);

  /// [automatic] is for the background download over Wi-Fi. It never starts
  /// again what the user stopped or removed since the app was opened.
  Future<void> start(MushafSource source, {bool automatic = false}) async {
    if (running(source) || (automatic && _declined.contains(source))) return;
    _stop.remove(source);
    if (automatic) {
      _automatic.add(source);
    } else {
      _automatic.remove(source);
      _declined.remove(source);
    }
    final files = ref.read(mushafFilesProvider);
    var saved = state[source]?.saved ?? 0;
    void publish({required bool running, bool failed = false}) {
      if (!ref.mounted) return;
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

    // At once, not after the count: that reads every saved page, and a second
    // press in the meantime would start a second download.
    publish(running: true);
    try {
      saved = await files.savedPages(source);
    } on Object {
      publish(running: false, failed: true);
      return;
    }
    publish(running: true);
    var failures = 0;
    var next = 1;
    Future<void> worker() async {
      while (next <= source.pages && !_stop.contains(source)) {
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
    if (saved >= source.pages && ref.mounted) {
      await ref.read(mushafSourceProvider.notifier).downloaded(source);
    }
  }

  /// The user stops it; what is saved stays.
  void stop(MushafSource source) {
    _declined.add(source);
    _stop.add(source);
  }

  /// Stops until the network is right again.
  void pause(MushafSource source) => _stop.add(source);

  Future<void> remove(MushafSource source) async {
    stop(source);
    await ref.read(mushafFilesProvider).remove(source);
    await ref.read(mushafSourceProvider.notifier).removed(source);
    await refresh(source);
  }
}
