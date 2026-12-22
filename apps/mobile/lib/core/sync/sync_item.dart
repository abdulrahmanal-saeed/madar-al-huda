/// The pieces the account copy is made of: one item per bookmark, lesson,
/// noted prayer and so on, so two phones only meet where they changed the
/// same thing.
library;

import 'dart:convert';

typedef SyncKey = ({String kind, String item});

/// An item as it is on this phone. [changedAt] is null where the phone does
/// not keep it; the change then counts from when it is noticed. Null [data]
/// means the user removed it.
typedef LocalItem = ({Object? data, DateTime? changedAt});

/// What the engine asks a source to save on the phone.
typedef SyncChange = ({Object? data, DateTime at});

/// One part of the app that has progress worth keeping.
abstract interface class SyncSource {
  /// The kinds it holds. A name is stored in the account, so it never changes.
  Set<String> get kinds;

  /// Everything on the phone, or null when it cannot be read now. An item
  /// missing from the answer was removed by the user.
  Future<Map<SyncKey, LocalItem>?> read();

  Future<void> write(Map<SyncKey, SyncChange> changes);

  /// Both sides changed [key] since [base], what they last agreed on (null
  /// when they never did). Neither [local] nor [remote] is null: a removal
  /// against a change is settled by which came later.
  Object? merge(
    SyncKey key, {
    required Object? base,
    required Object local,
    required Object remote,
    required bool localNewer,
  });
}

/// The same text for the same content, whatever order its fields came in.
String canonicalJson(Object? value) => jsonEncode(_ordered(value));

Object? _ordered(Object? value) => switch (value) {
  final Map<Object?, Object?> map => {
    for (final key in map.keys.map((key) => '$key').toList()..sort())
      key: _ordered(map[key]),
  },
  final List<Object?> list => [for (final item in list) _ordered(item)],
  _ => value,
};

bool sameJson(Object? a, Object? b) => canonicalJson(a) == canonicalJson(b);

/// Keeps what each side added since [base] and drops what either removed.
/// Without a base nothing is known to have been removed.
Set<T> mergeSets<T>(Set<T>? base, Set<T> local, Set<T> remote) => base == null
    ? {...local, ...remote}
    : {
        ...local.where((item) => remote.contains(item) || !base.contains(item)),
        ...remote.where((item) => !base.contains(item)),
      };

/// Field by field: the side that changed a field wins it, and the later side
/// wins a field both changed.
Map<String, Object?> mergeFields(
  Object? base,
  Map<String, Object?> local,
  Map<String, Object?> remote, {
  required bool localNewer,
}) {
  final before = base is Map<String, Object?> ? base : null;
  Object? pick(String key) {
    final mine = local[key], theirs = remote[key];
    if (before != null) {
      if (sameJson(mine, before[key])) return theirs;
      if (sameJson(theirs, before[key])) return mine;
    }
    return localNewer ? mine : theirs;
  }

  return {
    for (final key in {...local.keys, ...remote.keys}) key: ?pick(key),
  };
}
