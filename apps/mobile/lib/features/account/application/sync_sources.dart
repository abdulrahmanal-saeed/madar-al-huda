/// Everything an account keeps, one source per place it is stored on the
/// phone. What is not here is never uploaded: the prayer place, reminders,
/// downloads and display settings.
library;

import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show ProviderOrFamily;

import '../../../core/storage/key_value_store.dart';
import '../../../core/storage/storage_providers.dart';
import '../../../core/storage/sync_rows.dart' show SyncRow;
import '../../../core/sync/sync_item.dart';
import '../../academy/data/academy_data.dart';
import '../../academy/data/academy_user_store.dart';
import '../../adhkar/data/adhkar_progress.dart';
import '../../articles/data/article_reading.dart';
import '../../fiqh/data/fiqh_reading.dart';
import '../../hadith/data/hadith_app_data.dart';
import '../../hadith/data/hadith_favorites.dart';
import '../../hadith/data/hadith_repository.dart';
import '../../hadith/data/local/hadith_user_store.dart';
import '../../journeys/data/journeys_store.dart';
import '../../quran/application/memorization.dart';
import '../../quran/data/local_quran_bookmarks.dart';
import '../../quran/data/quran_services.dart';
import '../../tafsir/application/tafsir_providers.dart';
import '../../tasbih/application/tasbih_controller.dart';
import '../../worship/data/daily_reading_plan.dart';
import '../../worship/data/khatma.dart';
import '../../worship_log/application/worship_log_controller.dart';
import '../../worship_log/data/worship_log_store.dart';
import '../../worship_log/domain/worship_log.dart';
import 'account_name.dart';

typedef _Json = Map<String, Object?>;

/// Kept out of the account unless the user turns it on by itself.
const excuseKind = 'excuse';

/// [excuse] adds the days noted as having a valid excuse.
List<SyncSource> syncSources(Ref ref, {required bool excuse}) {
  final store = ref.read(keyValueStoreProvider);
  return [
    WorshipLogSource(
      () => ref.read(worshipLogStoreProvider.future),
      excuse: excuse,
      onWritten: () => ref.read(worshipLogProvider.notifier).reload(),
    ),
    AcademySource(
      () => ref.read(academyUserStoreProvider.future),
      onWritten: () => ref.read(academyProgressVersionProvider.notifier).bump(),
    ),
    HadithSource(
      () async => (await ref.read(hadithLocalProvider.future))?.user,
      onWritten: () => ref.read(hadithProgressVersionProvider.notifier).bump(),
    ),
    ...preferenceSources(store, (provider) => ref.invalidate(provider)),
  ];
}

/// The progress kept in preferences.
List<SyncSource> preferenceSources(
  KeyValueStore store,
  void Function(ProviderOrFamily provider) refresh,
) => [
  PreferenceSource(
    store,
    'profile',
    AccountName.key,
    split: (raw) => {'name': raw},
    join: (_, items) => items['name'] as String?,
    // A phone that just joined has only Google's name to offer.
    merge: (_, base, local, remote, localNewer) =>
        base != null && localNewer ? local : remote,
    onWritten: () => refresh(accountNameProvider),
  ),
  PreferenceSource(
    store,
    'bookmark',
    LocalQuranBookmarks.key,
    split: (raw) => {
      for (final item in (jsonDecode(raw) as List).cast<_Json>())
        item['id']! as String: item,
    },
    join: (_, items) => jsonEncode(
      items.values.cast<_Json>().toList()
        ..sort((a, b) => '${b['created']}'.compareTo('${a['created']}')),
    ),
    onWritten: () => refresh(quranBookmarksProvider),
  ),
  PreferenceSource(
    store,
    'quran_last',
    LocalReadingPosition.key,
    split: (raw) => {'last': jsonDecode(raw)},
    join: (_, items) => switch (items['last']) {
      null => null,
      final value => jsonEncode(value),
    },
    changedAt: (data) => DateTime.tryParse('${(data as List)[3]}'),
    onWritten: () => refresh(quranPositionProvider),
  ),
  PreferenceSource(
    store,
    'tafsir_last',
    TafsirLastRead.key,
    split: (raw) => {'last': raw},
    join: (_, items) => items['last'] as String?,
    onWritten: () => refresh(tafsirLastReadProvider),
  ),
  PreferenceSource(
    store,
    'memorized',
    Memorized.key,
    split: (raw) => jsonDecode(raw) as _Json,
    join: (_, items) => jsonEncode(items),
    merge: (_, base, local, remote, _) => mergeSets(
      base == null ? null : {...(base as List).cast<int>()},
      {...(local as List).cast<int>()},
      {...(remote as List).cast<int>()},
    ).toList()..sort(),
    onWritten: () => refresh(memorizedProvider),
  ),
  PreferenceSource(
    store,
    'khatma_plan',
    DailyReadingPlanController.key,
    split: (raw) => {'plan': raw},
    join: (_, items) => items['plan'] as String?,
    // Two phones that never met keep the khatma that is further along.
    merge: (_, base, local, remote, localNewer) {
      int read(Object plan) => int.tryParse('$plan'.split('|').last) ?? 0;
      final mine = base == null ? read(local) >= read(remote) : localNewer;
      return mine ? local : remote;
    },
    onWritten: () => refresh(dailyReadingPlanProvider),
  ),
  PreferenceSource(
    store,
    'khatma_goal',
    KhatmaGoalController.key,
    split: (raw) => {'goal': raw},
    join: (_, items) => items['goal'] as String?,
    onWritten: () => refresh(khatmaGoalProvider),
  ),
  PreferenceSource(
    store,
    'reading_day',
    ReadingLog.key,
    split: (raw) => jsonDecode(raw) as _Json,
    join: (_, items) => jsonEncode(items),
    merge: (_, base, local, remote, _) =>
        _addUp(base as int?, local as int, remote as int),
    onWritten: () => refresh(readingLogProvider),
  ),
  PreferenceSource(
    store,
    'adhkar',
    AdhkarProgressController.key,
    split: _splitAdhkar,
    join: _joinAdhkar,
    merge: _mergeAdhkar,
    onWritten: () => refresh(adhkarProgressProvider),
  ),
  PreferenceSource(
    store,
    'tasbih',
    TasbihController.key,
    split: (raw) => {'counter': jsonDecode(raw)},
    join: (_, items) => switch (items['counter']) {
      null => null,
      final value => jsonEncode(value),
    },
    merge: (_, base, local, remote, localNewer) {
      final mine = local as _Json, theirs = remote as _Json;
      return {
        ...localNewer ? mine : theirs,
        'total': _addUp(
          (base as _Json?)?['total'] as int?,
          mine['total'] as int? ?? 0,
          theirs['total'] as int? ?? 0,
        ),
      };
    },
    onWritten: () => refresh(tasbihProvider),
  ),
  PreferenceSource(
    store,
    'journey',
    journeysStorageKey,
    split: (raw) {
      final document = jsonDecode(raw) as _Json;
      return document['version'] == 1 ? document['journeys']! as _Json : null;
    },
    join: (_, items) => jsonEncode({'version': 1, 'journeys': items}),
    merge: _mergeJourney,
    onWritten: () => refresh(journeysStoreProvider),
  ),
  PreferenceSource(
    store,
    'hadith_favorite',
    HadithFavorites.key,
    split: (raw) => {for (final id in HadithFavorites.parse(raw)) id: true},
    join: (_, items) => items.keys.join(','),
    onWritten: () => refresh(hadithFavoritesProvider),
  ),
  _readingLists(
    store,
    'fiqh',
    FiqhReadingController.key,
    () => refresh(fiqhReadingProvider),
  ),
  _readingLists(
    store,
    'article',
    ArticleReadingController.key,
    () => refresh(articleReadingProvider),
  ),
];

/// What each phone added since they last agreed. Phones that never met may
/// have counted the same thing, so the larger count stands.
int _addUp(int? base, int local, int remote) => base == null
    ? (local > remote ? local : remote)
    : (remote + local - base).clamp(0, 1 << 52);

/// Favorites and history; the text size in the same document stays here.
PreferenceSource _readingLists(
  KeyValueStore store,
  String kind,
  String key,
  void Function() onWritten,
) => PreferenceSource(
  store,
  kind,
  key,
  split: (raw) {
    final document = jsonDecode(raw) as _Json;
    return {
      for (final list in const ['favorites', 'history'])
        if (document[list] case final List<Object?> ids when ids.isNotEmpty)
          list: ids,
    };
  },
  join: (raw, items) => jsonEncode({
    ...raw == null ? const <String, Object?>{} : jsonDecode(raw) as _Json,
    for (final list in const ['favorites', 'history'])
      list: items[list] ?? const <Object?>[],
  }),
  merge: (item, base, local, remote, localNewer) {
    final first = (localNewer ? local : remote) as List;
    final second = (localNewer ? remote : local) as List;
    final kept = item == 'history'
        ? {...first, ...second}
        : mergeSets<Object?>(
            base == null ? null : {...base as List},
            {...first},
            {...second},
          );
    return kept.take(item == 'history' ? 100 : kept.length).toList();
  },
  onWritten: onWritten,
);

const _adhkarSets = ['groups', 'merits', 'saved'];

/// Three lists the user chose, and one item for each day's counts.
_Json _splitAdhkar(String raw) {
  final document = jsonDecode(raw) as _Json;
  final days = <String, Map<String, _Json>>{};
  for (final field in const ['counts', 'variants']) {
    for (final entry in (document[field] as _Json? ?? const {}).entries) {
      final day = entry.key.split('/').first;
      ((days[day] ??= {})[field] ??= {})[entry.key] = entry.value;
    }
  }
  return {
    for (final set in _adhkarSets)
      if (document[set] case final List<Object?> ids when ids.isNotEmpty)
        set: ids,
    for (final MapEntry(:key, :value) in days.entries) 'day/$key': value,
  };
}

String _joinAdhkar(String? raw, _Json items) {
  final old = raw == null
      ? const <String, Object?>{}
      : jsonDecode(raw) as _Json;
  final days = [
    for (final MapEntry(:key, :value) in items.entries)
      if (key.startsWith('day/')) value! as _Json,
  ];
  return jsonEncode({
    for (final set in _adhkarSets) set: items[set] ?? const <Object?>[],
    for (final field in const ['counts', 'variants'])
      field: {for (final day in days) ...?day[field] as _Json?},
    'lastGroup': old['lastGroup'],
  });
}

Object _mergeAdhkar(
  String item,
  Object? base,
  Object local,
  Object remote,
  bool localNewer,
) {
  if (!item.startsWith('day/')) {
    return mergeSets<Object?>(
      base == null ? null : {...base as List},
      {...local as List},
      {...remote as List},
    ).toList();
  }
  final mine = local as _Json, theirs = remote as _Json;
  final counts = {...?theirs['counts'] as _Json?};
  for (final MapEntry(:key, :value)
      in (mine['counts'] as _Json? ?? {}).entries) {
    final other = counts[key];
    counts[key] = other is int && value is int && other > value ? other : value;
  }
  final variants = {
    ...?(localNewer ? theirs : mine)['variants'] as _Json?,
    ...?(localNewer ? mine : theirs)['variants'] as _Json?,
  };
  return {
    if (counts.isNotEmpty) 'counts': counts,
    if (variants.isNotEmpty) 'variants': variants,
  };
}

/// Sessions finished on either phone stay finished, unless the learner
/// started the journey again on one of them.
Object _mergeJourney(
  String item,
  Object? base,
  Object local,
  Object remote,
  bool localNewer,
) {
  final mine = local as _Json, theirs = remote as _Json;
  final newer = localNewer ? mine : theirs, older = localNewer ? theirs : mine;
  if (mine['started'] != theirs['started']) {
    // Never begun on one side: that side has nothing to lose.
    if (mine['started'] == null) return theirs;
    if (theirs['started'] == null) return mine;
    return newer;
  }
  final a = older['sessions'], b = newer['sessions'];
  if (a is! _Json || b is! _Json) return newer;
  return {
    ...newer,
    'sessions': {
      for (final id in {...a.keys, ...b.keys})
        id: switch ((a[id], b[id])) {
          (final _Json before, final _Json after) => {
            ...before,
            ...after,
            'steps': ?_union(before['steps'], after['steps']),
            'answers': ?switch ((before['answers'], after['answers'])) {
              (final _Json x, final _Json y) => {...x, ...y},
              (final x, final y) => y ?? x,
            },
          },
          (final before, final after) => after ?? before,
        },
    },
  };
}

List<Object?>? _union(Object? a, Object? b) => a == null && b == null
    ? null
    : ({...?a as List?, ...?b as List?}.toList()
        ..sort((x, y) => '$x'.compareTo('$y')));

/// Progress kept as one text under one key, taken apart into items.
class PreferenceSource implements SyncSource {
  PreferenceSource(
    this._store,
    this.kind,
    this._key, {
    required this._split,
    required this._join,
    required this._onWritten,
    this._merge,
    this._changedAt,
  });

  final KeyValueStore _store;
  final String kind;
  final String _key;

  /// Null when the text is not something this version understands.
  final _Json? Function(String raw) _split;

  /// The new text, or null to remove the key.
  final String? Function(String? raw, _Json items) _join;
  final void Function() _onWritten;
  final Object Function(
    String item,
    Object? base,
    Object local,
    Object remote,
    bool localNewer,
  )?
  _merge;
  final DateTime? Function(Object data)? _changedAt;

  @override
  Set<String> get kinds => {kind};

  _Json? _items() {
    final raw = _store.getString(_key);
    if (raw == null) return const {};
    try {
      return _split(raw);
    } on Object {
      return null;
    }
  }

  @override
  Future<Map<SyncKey, LocalItem>?> read() async {
    final items = _items();
    if (items == null) return null;
    return {
      for (final MapEntry(key: item, value: data) in items.entries)
        if (data != null)
          (kind: kind, item: item): (
            data: data,
            changedAt: _changedAt?.call(data),
          ),
    };
  }

  @override
  Future<void> write(Map<SyncKey, SyncChange> changes) async {
    // Text this version cannot read is not replaced.
    final items = _items();
    if (items == null) return;
    final next = {...items};
    for (final MapEntry(:key, :value) in changes.entries) {
      value.data == null ? next.remove(key.item) : next[key.item] = value.data;
    }
    final raw = _join(_store.getString(_key), next);
    raw == null ? await _store.remove(_key) : await _store.setString(_key, raw);
    _onWritten();
  }

  @override
  Object? merge(
    SyncKey key, {
    required Object? base,
    required Object local,
    required Object remote,
    required bool localNewer,
  }) =>
      _merge?.call(key.item, base, local, remote, localNewer) ??
      (localNewer ? local : remote);
}

/// Prayers, fasts and what is owed. Each record keeps its own time.
class WorshipLogSource implements SyncSource {
  WorshipLogSource(
    this._open, {
    required this.excuse,
    required this._onWritten,
  });

  final Future<WorshipLogStore?> Function() _open;
  final bool excuse;
  final Future<void> Function() _onWritten;

  static const _kind = 'worship';

  @override
  Set<String> get kinds => {_kind, if (excuse) excuseKind};

  static SyncKey _key(WorshipRecord record) => record.kind == LogKind.excuse
      ? (kind: excuseKind, item: record.key)
      : (kind: _kind, item: '${record.kind.name}/${record.key}');

  @override
  Future<Map<SyncKey, LocalItem>?> read() async {
    final records = await (await _open())?.records();
    if (records == null) return null;
    return {
      for (final record in records)
        if (excuse || record.kind != LogKind.excuse)
          _key(record): (
            data: record.deleted ? null : record.value,
            changedAt: record.updatedAt,
          ),
    };
  }

  @override
  Future<void> write(Map<SyncKey, SyncChange> changes) async {
    final kinds = LogKind.values.asNameMap();
    final records = <WorshipRecord>[];
    for (final MapEntry(:key, value: change) in changes.entries) {
      final cut = key.item.indexOf('/');
      final kind = key.kind == excuseKind
          ? LogKind.excuse
          : cut < 0
          ? null
          : kinds[key.item.substring(0, cut)];
      if (kind == null) continue;
      records.add(
        WorshipRecord(
          kind: kind,
          key: kind == LogKind.excuse ? key.item : key.item.substring(cut + 1),
          value: change.data as String? ?? '',
          updatedAt: change.at,
          deleted: change.data == null,
        ),
      );
    }
    await (await _open())?.replace(records);
    await _onWritten();
  }

  @override
  Object? merge(
    SyncKey key, {
    required Object? base,
    required Object local,
    required Object remote,
    required bool localNewer,
  }) => localNewer ? local : remote;
}

/// How one table's rows become items.
class SyncTable {
  const SyncTable(this.kind, this.table, this.id, {this.time, this.skip});

  final String kind;
  final String table;

  /// The columns that name a row.
  final List<String> id;

  /// The column with the time of the last change, where there is one.
  final String? time;

  /// A column that only means something on this phone.
  final String? skip;
}

abstract class _TablesSource implements SyncSource {
  const _TablesSource();

  List<SyncTable> get tables;
  Future<List<_Json>?> rows(String table);
  Future<void> apply(String table, List<SyncRow> changes);
  void onWritten();

  @override
  Set<String> get kinds => {for (final table in tables) table.kind};

  @override
  Future<Map<SyncKey, LocalItem>?> read() async {
    final items = <SyncKey, LocalItem>{};
    for (final table in tables) {
      final rows = await this.rows(table.table);
      if (rows == null) return null;
      for (final row in rows) {
        final item = [for (final column in table.id) row[column]].join('|');
        items[(kind: table.kind, item: item)] = (
          data: {
            for (final MapEntry(:key, :value) in row.entries)
              if (value != null && key != table.skip && !table.id.contains(key))
                key: value,
          },
          changedAt: switch (row[table.time]) {
            final String at => DateTime.tryParse(at),
            _ => null,
          },
        );
      }
    }
    return items;
  }

  @override
  Future<void> write(Map<SyncKey, SyncChange> changes) async {
    for (final table in tables) {
      final mine = [
        for (final MapEntry(:key, :value) in changes.entries)
          if (key.kind == table.kind)
            if (key.item.split('|') case final id
                when id.length == table.id.length)
              (
                id: <String, Object?>{
                  for (final (i, column) in table.id.indexed) column: id[i],
                },
                row: value.data as _Json?,
              ),
      ];
      if (mine.isNotEmpty) await apply(table.table, mine);
    }
    onWritten();
  }
}

/// Lessons, answers, attempts, reviews, achievements and certificates.
class AcademySource extends _TablesSource {
  const AcademySource(this._open, {required this._onWritten});

  final Future<AcademyUserStore?> Function() _open;
  final void Function() _onWritten;

  static const _lesson = 'academy_lesson';
  static const _achievement = 'academy_achievement';
  static const _card = 'academy_card';

  @override
  List<SyncTable> get tables => const [
    SyncTable(_lesson, 'academy_lesson_progress', [
      'lesson_id',
    ], time: 'updated_at'),
    SyncTable('academy_activity', 'academy_activity_results', [
      'activity_id',
    ], time: 'completed_at'),
    SyncTable(
      'academy_attempt',
      'academy_attempts',
      ['kind', 'assessment_id', 'taken_at'],
      time: 'taken_at',
      skip: 'id',
    ),
    SyncTable(_card, 'academy_review_cards', [
      'card_id',
    ], time: 'last_reviewed_at'),
    SyncTable(_achievement, 'academy_achievements', ['id'], time: 'earned_at'),
    SyncTable('academy_certificate', 'academy_certificates', [
      'id',
    ], time: 'issued_at'),
    SyncTable(
      'academy_exam_start',
      'academy_exam_starts',
      ['exam_id', 'started_at'],
      time: 'started_at',
      skip: 'id',
    ),
  ];

  @override
  Future<List<Map<String, Object?>>?> rows(String table) async =>
      (await _open())?.syncRows(table);

  @override
  Future<void> apply(String table, List<SyncRow> changes) async =>
      (await _open())?.applySyncRows(table, changes);

  @override
  void onWritten() => _onWritten();

  @override
  Object? merge(
    SyncKey key, {
    required Object? base,
    required Object local,
    required Object remote,
    required bool localNewer,
  }) {
    final mine = local as _Json, theirs = remote as _Json;
    final newer = localNewer ? mine : theirs;
    String? earliest(String column) =>
        switch ((mine[column] as String?, theirs[column] as String?)) {
          (final a?, final b?) => a.compareTo(b) < 0 ? a : b,
          (final a, final b) => a ?? b,
        };
    return switch (key.kind) {
      // A finished lesson never goes back to unfinished.
      _lesson => {
        ...newer,
        if (mine['status'] == 'completed' || theirs['status'] == 'completed')
          'status': 'completed',
        'started_at': ?earliest('started_at'),
        'completed_at': ?earliest('completed_at'),
      },
      _achievement => {'earned_at': ?earliest('earned_at')},
      _card => {
        ...newer,
        'lapses': _addUp(
          (base as _Json?)?['lapses'] as int?,
          mine['lapses'] as int? ?? 0,
          theirs['lapses'] as int? ?? 0,
        ),
      },
      _ => newer,
    };
  }
}

/// The hadith encyclopedia: favorites, reading, memorizing and positions.
class HadithSource extends _TablesSource {
  const HadithSource(this._open, {required this._onWritten});

  final Future<HadithUserStore?> Function() _open;
  final void Function() _onWritten;

  @override
  List<SyncTable> get tables => const [
    SyncTable('hadith', 'hadith_user_progress', [
      'stable_id',
    ], time: 'updated_at'),
    SyncTable('hadith_position', 'hadith_reading_positions', [
      'book_id',
    ], time: 'updated_at'),
  ];

  @override
  Future<List<Map<String, Object?>>?> rows(String table) async =>
      (await _open())?.syncRows(table);

  @override
  Future<void> apply(String table, List<SyncRow> changes) async =>
      (await _open())?.applySyncRows(table, changes);

  @override
  void onWritten() => _onWritten();

  @override
  Object? merge(
    SyncKey key, {
    required Object? base,
    required Object local,
    required Object remote,
    required bool localNewer,
  }) {
    if (key.kind != 'hadith') return localNewer ? local : remote;
    final mine = local as _Json, theirs = remote as _Json;
    return {
      ...mergeFields(base, mine, theirs, localNewer: localNewer),
      'updated_at': (localNewer ? mine : theirs)['updated_at'],
      // Phones that never met keep what either of them marked.
      if (base == null)
        for (final flag in const ['favorite', 'bookmarked'])
          flag: mine[flag] == 1 || theirs[flag] == 1 ? 1 : 0,
    };
  }
}
