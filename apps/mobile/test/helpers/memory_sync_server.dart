import 'dart:convert';

import 'package:madar_al_huda/core/sync/sync_item.dart';
import 'package:madar_al_huda/core/sync/sync_server.dart';

/// The rules of the user_progress migration, held in memory: one numbered row
/// per item, and the later change of an item stays.
class MemorySyncServer implements SyncServer {
  final rows = <SyncKey, RemoteItem>{};
  var _rev = 0;
  bool offline = false;
  bool deleted = false;

  /// Uploads left before the connection drops, or null for never.
  int? savesLeft;

  /// Runs while a phone waits for an answer.
  void Function()? onPull;

  void _reach() {
    if (offline) throw StateError('offline');
  }

  @override
  Future<List<RemoteItem>> changesAfter(int rev) async {
    _reach();
    onPull?.call();
    final after = rows.values.where((row) => row.rev > rev).toList()
      ..sort((a, b) => a.rev.compareTo(b.rev));
    return after.take(pullPage).toList();
  }

  @override
  Future<Set<SyncKey>> save(List<Upload> items) async {
    _reach();
    if (savesLeft case final left?) {
      if (left == 0) throw StateError('connection lost');
      savesLeft = left - 1;
    }
    final refused = <SyncKey>{};
    for (final item in items) {
      final known = rows[item.key];
      if (known != null && item.changedAt.isBefore(known.changedAt)) {
        refused.add(item.key);
        continue;
      }
      rows[item.key] = (
        key: item.key,
        // As it comes back from the network.
        data: jsonDecode(jsonEncode(item.data)),
        changedAt: item.changedAt.toUtc(),
        rev: ++_rev,
      );
    }
    return refused;
  }

  @override
  Future<void> forget(String kind) async {
    _reach();
    rows.removeWhere((key, _) => key.kind == kind);
  }

  @override
  Future<void> deleteAccount() async {
    _reach();
    rows.clear();
    deleted = true;
  }
}
