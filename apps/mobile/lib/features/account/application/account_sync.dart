import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:path_provider/path_provider.dart';
import 'package:sqflite/sqflite.dart' as sqflite;

import '../../../core/auth/account_auth.dart';
import '../../../core/auth/firebase_account_auth.dart';
import '../../../core/storage/storage_providers.dart';
import '../../../core/sync/firestore_sync_server.dart';
import '../../../core/sync/sync_engine.dart';
import '../../../core/sync/sync_server.dart';
import '../../../core/sync/sync_shadow.dart';
import 'account_name.dart';
import 'sync_sources.dart';

/// An account from before the move to Firebase. Its number changed with the
/// move, so another number does not mean another person.
bool isOldAccount(String id) => _oldAccount.hasMatch(id);

final _oldAccount = RegExp(r'^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$');

/// The account's copy, or null in a build without accounts.
final syncServerProvider = Provider<SyncServer?>((ref) {
  final auth = ref.watch(accountAuthProvider);
  return auth is FirebaseAccountAuth
      ? FirestoreSyncServer(project: auth.project, auth: auth)
      : null;
});

final syncShadowProvider = FutureProvider<SyncShadow?>((ref) async {
  if (kIsWeb) return null;
  try {
    final support = await getApplicationSupportDirectory();
    final shadow = await SyncShadow.open(
      sqflite.databaseFactory,
      '${support.path}/account_sync.db',
    );
    ref.onDispose(() => unawaited(shadow.close()));
    return shadow;
  } on Object {
    return null;
  }
}, retry: (_, _) => null);

/// What the user decided about keeping their progress in their account.
class AccountSyncState {
  const AccountSyncState({
    this.user,
    this.on = false,
    this.excuse = false,
    this.lastSync,
    this.running = false,
    this.failed = false,
  });

  /// Who the decision is for. Another account is asked again.
  final String? user;

  /// They agreed to keep their progress in the account.
  final bool on;

  /// They also agreed to keep the days noted with a valid excuse there.
  final bool excuse;
  final DateTime? lastSync;
  final bool running;

  /// The last try did not finish; nothing on the phone is lost by that.
  final bool failed;

  bool onFor(String? id) => on && id != null && user == id;

  /// Whether [id] has answered, either way.
  bool answered(String id) => user == id;

  AccountSyncState copyWith({
    bool? on,
    bool? excuse,
    DateTime? lastSync,
    bool? running,
    bool? failed,
  }) => AccountSyncState(
    user: user,
    on: on ?? this.on,
    excuse: excuse ?? this.excuse,
    lastSync: lastSync ?? this.lastSync,
    running: running ?? this.running,
    failed: failed ?? this.failed,
  );
}

final accountSyncProvider =
    NotifierProvider<AccountSyncController, AccountSyncState>(
      AccountSyncController.new,
    );

/// Whether progress on this phone also goes to the signed-in account.
final progressInAccountProvider = Provider.autoDispose<bool>(
  (ref) =>
      ref.watch(accountSyncProvider).onFor(ref.watch(signedInUserProvider)?.id),
);

/// Whether the days noted with a valid excuse go there too.
final excusesInAccountProvider = Provider.autoDispose<bool>(
  (ref) =>
      ref.watch(progressInAccountProvider) &&
      ref.watch(accountSyncProvider.select((sync) => sync.excuse)),
);

class AccountSyncController extends Notifier<AccountSyncState> {
  static const key = 'account.sync.v1';

  Future<void>? _running;

  @override
  AccountSyncState build() {
    final raw = ref.watch(keyValueStoreProvider).getString(key);
    try {
      final data = jsonDecode(raw ?? '{}') as Map<String, Object?>;
      return AccountSyncState(
        user: data['user'] as String?,
        on: data['on'] == true,
        excuse: data['excuse'] == true,
        lastSync: DateTime.tryParse('${data['last']}'),
      );
    } on Object {
      return const AccountSyncState();
    }
  }

  /// Who may keep progress in their account: not someone whose address was
  /// never confirmed.
  AccountUser? get _user =>
      switch (ref.read(accountAuthProvider)?.currentUser) {
        final user? when user.confirmed => user,
        _ => null,
      };

  Future<void> _save(AccountSyncState next) async {
    state = next;
    await ref
        .read(keyValueStoreProvider)
        .setString(
          key,
          jsonEncode({
            'user': next.user,
            'on': next.on,
            'excuse': next.excuse,
            'last': ?next.lastSync?.toUtc().toIso8601String(),
          }),
        );
  }

  /// Whether this phone's progress was last kept in someone else's account.
  Future<bool> usedByAnother() async {
    final shadow = await ref.read(syncShadowProvider.future);
    final owner = await shadow?.meta(SyncEngine.ownerKey);
    return owner != null && owner != _user?.id && !isOldAccount(owner);
  }

  /// The user agreed. Nothing leaves the phone before this.
  Future<void> turnOn({bool excuse = false}) async {
    final user = _user;
    if (user == null) return;
    // Google's name to begin with. One chosen earlier in this account arrives
    // with the first sync and replaces it.
    final before = state.user;
    final someoneElse =
        before != null && before != user.id && !isOldAccount(before);
    if (someoneElse || ref.read(accountNameProvider) == null) {
      if (user.name case final name?) {
        await ref.read(accountNameProvider.notifier).save(name);
      }
    }
    await _save(AccountSyncState(user: user.id, on: true, excuse: excuse));
    await syncNow();
  }

  /// Not now, or no longer. What the account already has stays there.
  Future<void> turnOff() async {
    final user = _user;
    if (user == null) return;
    await _running;
    await _save(
      AccountSyncState(
        user: user.id,
        excuse: state.user == user.id && state.excuse,
        lastSync: state.user == user.id ? state.lastSync : null,
      ),
    );
  }

  /// Turning it off also takes those days out of the account. Throws, and
  /// changes nothing, when the account cannot be reached.
  Future<void> keepExcuses({required bool on}) async {
    if (!state.onFor(_user?.id)) return;
    await _running;
    if (!on) {
      final engine = await _engine();
      if (engine == null) throw StateError('No account');
      await engine.forget(excuseKind);
    }
    await _save(state.copyWith(excuse: on));
    await syncNow();
  }

  Future<SyncEngine?> _engine() async {
    final server = ref.read(syncServerProvider);
    final shadow = await ref.read(syncShadowProvider.future);
    if (server == null || shadow == null) return null;
    final user = _user?.id;
    return SyncEngine(
      shadow: shadow,
      server: server,
      sources: syncSources(ref, excuse: state.excuse),
      allowed: () => ref.mounted && state.onFor(user) && _user?.id == user,
    );
  }

  /// Brings phone and account together. Two calls share one run.
  Future<void> syncNow() => _running ??= _sync().whenComplete(() {
    _running = null;
  });

  Future<void> _sync() async {
    final user = _user?.id;
    if (!state.onFor(user)) return;
    state = state.copyWith(running: true, failed: false);
    try {
      final engine = await _engine();
      if (engine == null) throw StateError('No account');
      await engine.adopt(user!);
      await engine.sync();
      if (!ref.mounted || !state.onFor(user)) return;
      await _save(
        state.copyWith(running: false, failed: false, lastSync: DateTime.now()),
      );
    } on Object {
      // Offline, or the server is away. The next run continues from here.
      if (ref.mounted) state = state.copyWith(running: false, failed: true);
    }
  }

  /// Deletes the account and all it holds. The phone keeps its progress.
  Future<void> deleteAccount() async {
    final server = ref.read(syncServerProvider);
    final auth = ref.read(accountAuthProvider);
    if (server == null || auth == null) throw StateError('No account');
    await _running;
    try {
      await server.deleteAccount();
    } on Object {
      // Part of it may be gone already. Nothing more is sent to an account
      // that is being deleted, unless they ask for it again.
      await (await ref.read(syncShadowProvider.future))?.clear();
      await turnOff();
      rethrow;
    }
    await (await ref.read(syncShadowProvider.future))?.clear();
    await _save(const AccountSyncState());
    try {
      await auth.signOut();
    } on Object {
      // The session is gone from the phone; the account no longer exists.
    }
  }
}
