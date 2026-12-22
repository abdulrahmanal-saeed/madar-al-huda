import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/managed_library.dart';
import 'quran_services.dart';

/// The approved recitation sources, by the keys the dashboard uses. The owner
/// can order them and switch them off; no other source can be named.
abstract final class AudioSourceKey {
  static const foundation = 'quran-foundation';
  static const publisher = 'mp3quran';
  static const all = [foundation, publisher];
}

/// The sources in use, the preferred first.
final audioSourcesProvider = Provider<List<String>>((ref) {
  final feed = ref.watch(managedLibraryProvider).asData?.value;
  return parseAudioSources(publishedQuran(feed)['audioSources']);
});

/// Falls back to the built-in order when the list is missing, incomplete,
/// names an unknown source or leaves none: a damaged list never mutes the app.
List<String> parseAudioSources(Object? raw) {
  if (raw is! List<Object?>) return AudioSourceKey.all;
  final order = <String>[];
  final enabled = <String>[];
  for (final row in raw) {
    if (row case {'key': final String key, 'enabled': final bool on}
        when AudioSourceKey.all.contains(key) && !order.contains(key)) {
      order.add(key);
      if (on) enabled.add(key);
    } else {
      return AudioSourceKey.all;
    }
  }
  return order.length == AudioSourceKey.all.length && enabled.isNotEmpty
      ? List.unmodifiable(enabled)
      : AudioSourceKey.all;
}

/// The readings the dashboard can name (QURAN_RIWAYAT), Arabic and English.
const riwayaNames = {
  'hafs': ('رواية حفص', 'Hafs'),
  'warsh': ('رواية ورش', 'Warsh'),
  'qalon': ('رواية قالون', 'Qalun'),
  'shuba': ('رواية شعبة', 'Shubah'),
  'douri': ('رواية الدوري', 'Al-Duri'),
  'susi': ('رواية السوسي', 'Al-Susi'),
};

class ChapterReciter {
  const ChapterReciter({
    required this.key,
    required this.arabicName,
    required this.englishName,
    this.publisher,
    this.downloadBase,
    this.foundationId,
    this.unavailable = const {},
    this.streamsPublisher = true,
    this.publisherFirst = false,
    this.stopped = const {},
    this.riwaya = 'hafs',
    this.highlights = true,
    this.portrait,
  });

  final String key;
  final String arabicName;
  final String englishName;
  final String? publisher;
  final Uri? downloadBase;
  final int? foundationId;

  /// Surahs the source has no recording of.
  final Set<int> unavailable;

  /// Surahs the owner stopped offering. A copy already on the device stays,
  /// and can still be removed.
  final Set<int> stopped;

  /// The reading recited, one of [riwayaNames].
  final String riwaya;

  /// Whether the verse being recited is marked on the page.
  final bool highlights;
  final Uri? portrait;

  /// Whether the publisher's recordings may be fetched now. Recordings
  /// already saved on the device play either way.
  final bool streamsPublisher;

  /// Whether the publisher is preferred to Quran Foundation.
  final bool publisherFirst;

  ChapterReciter _withSources(List<String> sources, {int? foundation}) =>
      foundation == null && listEquals(sources, AudioSourceKey.all)
      ? this
      : ChapterReciter(
          key: key,
          arabicName: arabicName,
          englishName: englishName,
          publisher: publisher,
          downloadBase: downloadBase,
          foundationId: sources.contains(AudioSourceKey.foundation)
              ? foundation
              : null,
          unavailable: unavailable,
          streamsPublisher: sources.contains(AudioSourceKey.publisher),
          publisherFirst: sources.first == AudioSourceKey.publisher,
          stopped: stopped,
          riwaya: riwaya,
          highlights: highlights,
          portrait: portrait,
        );

  ChapterReciter _withDetails(Map<String, Object?>? row) {
    if (row == null) return this;
    final portrait = Uri.tryParse('${row['portrait'] ?? ''}');
    final stopped = {
      if (row['disabledSurahs'] case final List<Object?> surahs)
        ...surahs.whereType<int>(),
    };
    return ChapterReciter(
      key: key,
      arabicName: arabicName,
      englishName: englishName,
      publisher: publisher,
      downloadBase: downloadBase,
      foundationId: foundationId,
      // The reader's own list already leaves out what the owner stopped.
      unavailable: unavailable.difference(stopped),
      stopped: stopped,
      riwaya: riwayaNames.containsKey(row['riwaya'])
          ? row['riwaya']! as String
          : riwaya,
      highlights: row['timing'] != 'none',
      portrait:
          portrait != null && portrait.scheme == 'https' && portrait.host != ''
          ? portrait
          : null,
    );
  }

  /// The riwaya's name when it is not Hafs, whose text the Mushaf shows.
  String? otherRiwaya(String language) => switch (riwayaNames[riwaya]) {
    final names? when riwaya != 'hafs' =>
      language == 'ar' ? names.$1 : names.$2,
    _ => null,
  };

  /// The publisher's recording, when it may be fetched.
  Uri? publisherStream(int chapter) =>
      streamsPublisher && covers(chapter) ? publisherAudio(chapter) : null;

  String name(String language) => language == 'ar' ? arabicName : englishName;

  /// Whether [chapter] is offered now.
  bool covers(int chapter) => _recorded(chapter) && !stopped.contains(chapter);

  bool _recorded(int chapter) =>
      chapter >= 1 && chapter <= 114 && !unavailable.contains(chapter);

  bool get hasOfflineAudio => publisher != null || downloadBase != null;

  /// The MP3Quran folder holding this reciter's recordings, if any.
  Uri? get audioFolder =>
      downloadBase ??
      (publisher == null
          ? null
          : Uri.https('cdn.mp3quran.net', '/audio/$publisher/r1/'));

  Uri? publisherAudio(int chapter) {
    final base = downloadBase;
    if (!_recorded(chapter)) return null;
    final number = chapter.toString().padLeft(3, '0');
    if (base != null) return base.resolve('$number.mp3');
    final edition = publisher;
    if (edition == null) return null;
    return Uri.https('cdn.mp3quran.net', '/audio/$edition/r1/$number.mp3');
  }
}

/// The Yousef Heiba catalogue snapshot is intersected with the publisher's
/// coverage for the verified Hafs murattal editions (see CONTENT_SOURCES).
const publishedChapterReciters = [
  ChapterReciter(
    key: '159',
    arabicName: 'ماهر المعيقلي',
    englishName: 'Maher Al Muaiqly',
    publisher: 'maher-muaiqly',
  ),
  ChapterReciter(
    key: 'mp3quran-121',
    arabicName: 'محمود علي البنا',
    englishName: 'Mahmoud Ali Al-Banna',
    publisher: 'mahmoud-banna',
  ),
  ChapterReciter(
    key: 'mp3quran-253',
    arabicName: 'إسلام صبحي',
    englishName: 'Islam Sobhi',
    publisher: 'islam-sobhi',
    unavailable: {
      3,
      4,
      6,
      7,
      8,
      9,
      10,
      16,
      22,
      28,
      33,
      37,
      39,
      40,
      43,
      45,
      65,
      69,
      105,
      112,
      113,
    },
  ),
];

List<ChapterReciter> chapterRecitersFor(
  int chapter,
  Iterable<QuranResource> verifiedFoundation, {
  Iterable<ChapterReciter> published = publishedChapterReciters,
  bool configured = false,
  List<String> sources = AudioSourceKey.all,
}) {
  final foundation = {for (final item in verifiedFoundation) item.id: item};
  final maher = foundation.remove(159);
  return [
    for (final reader in published)
      if (reader.covers(chapter))
        reader._withSources(
          sources,
          foundation: reader.key == '159' ? maher?.id : null,
        ),
    if (!configured && sources.contains(AudioSourceKey.foundation))
      for (final item in foundation.values)
        ChapterReciter(
          key: '${item.id}',
          arabicName: item.name,
          englishName: item.name,
          foundationId: item.id,
        ),
  ];
}

typedef ReciterSelection = ({
  bool configured,
  List<ChapterReciter> active,
  List<ChapterReciter> all,
});

const defaultReciterSelection = (
  configured: false,
  active: publishedChapterReciters,
  all: publishedChapterReciters,
);

final reciterSelectionProvider = Provider<ReciterSelection>((ref) {
  final feed = ref.watch(managedLibraryProvider).asData?.value;
  final details = {
    if (publishedQuran(feed)['reciters'] case final List<Object?> rows)
      for (final row in rows.whereType<Map<String, Object?>>())
        if (row['id'] case final String id) id: row,
  };
  final original = {
    for (final reciter in publishedChapterReciters)
      reciter.key: reciter._withDetails(details[reciter.key]),
  };
  final data = feed?['reciters'];
  if (data is! List<Object?>) {
    final readers = original.values.toList();
    return details.isEmpty
        ? defaultReciterSelection
        : (configured: false, active: readers, all: readers);
  }
  final all = {...original};
  final active = <String, ChapterReciter>{};
  for (final item in data.whereType<Map<String, Object?>>()) {
    final id = item['id'];
    if (id is! String) continue;
    final current =
        original[id] ?? _licensedReader(id, item)?._withDetails(details[id]);
    if (current == null) continue;
    all[id] = current;
    if (item['enabled'] == true) active[id] = current;
  }
  return (
    configured: true,
    active: active.values.toList(),
    all: all.values.toList(),
  );
});

ChapterReciter? _licensedReader(String id, Map<String, Object?> item) {
  final value = item['base'];
  final arabic = item['ar'];
  final english = item['en'];
  final chapters = item['chapters'];
  if (!RegExp(r'^mp3quran-\d+-\d+$').hasMatch(id) ||
      value is! String ||
      arabic is! String ||
      english is! String ||
      chapters is! List<Object?> ||
      chapters.isEmpty) {
    return null;
  }
  final base = Uri.tryParse(value);
  if (base == null ||
      base.scheme != 'https' ||
      !base.host.endsWith('.mp3quran.net') ||
      base.userInfo.isNotEmpty ||
      base.hasQuery ||
      base.hasFragment ||
      !base.path.endsWith('/')) {
    return null;
  }
  return ChapterReciter(
    key: id,
    arabicName: arabic,
    englishName: english,
    downloadBase: base,
    unavailable: {
      for (var chapter = 1; chapter <= 114; chapter++)
        if (!chapters.contains(chapter)) chapter,
    },
  );
}
