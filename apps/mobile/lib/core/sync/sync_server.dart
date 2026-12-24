/// The account's copy on the server. Every item belongs to one user, and the
/// server itself refuses anyone else (see firebase/firestore.rules).
library;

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
