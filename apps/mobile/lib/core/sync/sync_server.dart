/// The account's copy on the server. Every row belongs to one user, and the
/// database itself refuses anyone else (see the user_progress migration).
library;

import 'package:supabase_flutter/supabase_flutter.dart';

import 'sync_item.dart';

typedef RemoteItem = ({SyncKey key, Object? data, DateTime changedAt, int rev});

typedef Upload = ({SyncKey key, Object? data, DateTime changedAt});

abstract interface class SyncServer {
  /// Items that arrived after [rev], oldest first, at most [pullPage].
  Future<List<RemoteItem>> changesAfter(int rev);

  /// Saves [items] and returns those left out because the account already has
  /// a later change.
  Future<Set<SyncKey>> save(List<Upload> items);

  /// Removes every item of [kind], leaving no trace of which there were.
  Future<void> forget(String kind);

  /// Deletes the account and everything in it.
  Future<void> deleteAccount();
}

const pullPage = 500;

class SupabaseSyncServer implements SyncServer {
  SupabaseSyncServer(this._client);

  final SupabaseClient _client;
  static const _table = 'user_progress';
  static const _patience = Duration(seconds: 30);

  String get _user =>
      _client.auth.currentUser?.id ?? (throw StateError('Not signed in'));

  @override
  Future<List<RemoteItem>> changesAfter(int rev) async {
    final rows = await _client
        .from(_table)
        .select('kind,item,data,changed_at,rev')
        .eq('user_id', _user)
        .gt('rev', rev)
        .order('rev', ascending: true)
        .limit(pullPage)
        .timeout(_patience);
    return [
      for (final row in rows)
        (
          key: (kind: row['kind'] as String, item: row['item'] as String),
          data: row['data'],
          changedAt: DateTime.parse(row['changed_at'] as String).toUtc(),
          rev: row['rev'] as int,
        ),
    ];
  }

  @override
  Future<Set<SyncKey>> save(List<Upload> items) async {
    final left = await _client
        .rpc<List<dynamic>>(
          'push_progress',
          params: {
            'changes': [
              for (final item in items)
                {
                  'kind': item.key.kind,
                  'item': item.key.item,
                  'data': item.data,
                  'changed_at': item.changedAt.toUtc().toIso8601String(),
                },
            ],
          },
        )
        .timeout(_patience);
    return {
      for (final row in left.cast<Map<String, dynamic>>())
        (kind: row['kind'] as String, item: row['item'] as String),
    };
  }

  @override
  Future<void> forget(String kind) => _client
      .from(_table)
      .delete()
      .eq('user_id', _user)
      .eq('kind', kind)
      .timeout(_patience);

  @override
  Future<void> deleteAccount() =>
      _client.rpc<void>('delete_my_account').timeout(_patience);
}
