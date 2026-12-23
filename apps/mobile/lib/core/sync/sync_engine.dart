/// Keeps the phone and the account alike: notice what changed here, bring
/// what changed elsewhere, settle what changed in both, then upload.
///
/// Stopping at any point is safe. Whatever was not finished is still pending
/// and the next run takes it up again.
library;

import 'dart:convert';

import 'sync_item.dart';
import 'sync_server.dart';
import 'sync_shadow.dart';

class SyncEngine {
  SyncEngine({
    required this.shadow,
    required this.server,
    required this.sources,
    this.clock = DateTime.now,
    this.allowed,
  });

  final SyncShadow shadow;
  final SyncServer server;
  final List<SyncSource> sources;
  final DateTime Function() clock;

  /// Asked before each exchange: the user may sign out, or sign in with
  /// another account, while a run is under way.
  final bool Function()? allowed;

  void _check() {
    if (allowed?.call() == false) throw StateError('No longer this account');
  }

  static const ownerKey = 'owner';
  static const _cursor = 'rev';
  static const _kinds = 'kinds';

  /// One upload stays well under what the server takes.
  static const _uploadItems = 200;
  static const _uploadBytes = 400 * 1024;

  /// The server refuses a larger item, so it is kept on the phone only.
  static const maxItemBytes = 40 * 1024;

  DateTime get _now => clock().toUtc();

  /// Makes the shadow [user]'s. Another account starts from nothing agreed:
  /// both sides are then added together and nothing is taken as removed.
  Future<void> adopt(String user) async {
    if (await shadow.meta(ownerKey) == user) return;
    await shadow.clear();
    await shadow.save(const {}, meta: {ownerKey: user});
  }

  /// Notes what changed on the phone since the last look. Needs no network,
  /// so a change made offline keeps the time it was made.
  Future<void> scan() => _scan(sources);

  Future<Map<SyncKey, ShadowItem>> _scan(List<SyncSource> from) async {
    final known = await shadow.load();
    final now = _now;
    final changed = <SyncKey, ShadowItem>{};
    for (final source in from) {
      final here = await source.read();
      // Not readable now is not the same as removed.
      if (here == null) continue;
      for (final MapEntry(:key, value: item) in here.entries) {
        final seen = known[key];
        if (seen == null ? item.data == null : sameJson(item.data, seen.data)) {
          continue;
        }
        changed[key] = ShadowItem(
          data: item.data,
          base: seen?.base,
          changedAt: item.changedAt?.toUtc() ?? now,
          pending: true,
        );
      }
      for (final MapEntry(:key, value: seen) in known.entries) {
        if (source.kinds.contains(key.kind) &&
            seen.data != null &&
            !here.containsKey(key)) {
          changed[key] = ShadowItem(
            data: null,
            base: seen.base,
            changedAt: now,
            pending: true,
          );
        }
      }
    }
    await shadow.save(changed);
    return known..addAll(changed);
  }

  Future<void> sync() async {
    final sourceOf = {
      for (final source in sources)
        for (final kind in source.kinds) kind: source,
    };
    final items = await _scan(sources);
    // A kind this phone did not keep before was skipped until now.
    final kinds = (sourceOf.keys.toList()..sort()).join(',');
    if (await shadow.meta(_kinds) != kinds) {
      await shadow.save(const {}, meta: {_cursor: '0', _kinds: kinds});
    }
    // Uploading can lose to a change that arrived meanwhile; bringing that
    // one down settles it. Twice is already rare.
    for (var round = 0; round < 3; round++) {
      await _pull(items, sourceOf);
      if (!await _push(items, sourceOf)) return;
    }
  }

  Future<void> _pull(
    Map<SyncKey, ShadowItem> items,
    Map<String, SyncSource> sourceOf,
  ) async {
    var rev = int.tryParse(await shadow.meta(_cursor) ?? '') ?? 0;
    while (true) {
      _check();
      final page = await server.changesAfter(rev);
      _check();
      if (page.isEmpty) return;
      final settled = <SyncKey, ShadowItem>{};
      final writes = <SyncSource, Map<SyncKey, SyncChange>>{};
      for (final remote in page) {
        final source = sourceOf[remote.key.kind];
        if (source == null) continue;
        final mine = items[remote.key];
        final next = _settle(source, remote, mine);
        settled[remote.key] = next;
        if (!sameJson(next.data, mine?.data)) {
          (writes[source] ??= {})[remote.key] = (
            data: next.data,
            at: next.changedAt,
          );
        }
      }
      for (final MapEntry(key: source, value: changes) in writes.entries) {
        await source.write(changes);
        // A source may store less than it was given, for example when a newer
        // version of the app wrote it. That difference is not the user's.
        final here = await source.read();
        for (final key in changes.keys) {
          final next = settled[key]!;
          final stored = here == null ? next.data : here[key]?.data;
          if (sameJson(stored, next.data)) continue;
          settled[key] = ShadowItem(
            data: stored,
            base: next.base,
            changedAt: next.changedAt,
            pending: next.pending,
          );
        }
      }
      rev = page.last.rev;
      await shadow.save(settled, meta: {_cursor: '$rev'});
      items.addAll(settled);
      if (page.length < pullPage) return;
    }
  }

  ShadowItem _settle(SyncSource source, RemoteItem remote, ShadowItem? mine) {
    final theirs = ShadowItem(
      data: remote.data,
      base: remote.data,
      changedAt: remote.changedAt,
    );
    if (mine == null || !mine.pending || sameJson(mine.data, remote.data)) {
      return theirs;
    }
    final localNewer = mine.changedAt.isAfter(remote.changedAt);
    final local = mine.data, other = remote.data;
    final merged = local == null || other == null
        ? (localNewer ? local : other)
        : source.merge(
            remote.key,
            base: mine.base,
            local: local,
            remote: other,
            localNewer: localNewer,
          );
    if (sameJson(merged, remote.data)) return theirs;
    // What was settled is later than both, so the account takes it.
    final after = remote.changedAt.add(const Duration(milliseconds: 1));
    return ShadowItem(
      data: merged,
      base: remote.data,
      changedAt: localNewer ? mine.changedAt : after,
      pending: true,
    );
  }

  /// Returns whether the account refused some because it has a later change.
  Future<bool> _push(
    Map<SyncKey, ShadowItem> items,
    Map<String, SyncSource> sourceOf,
  ) async {
    var refused = false;
    var batch = <SyncKey>[];
    var bytes = 0;

    Future<void> send() async {
      if (batch.isEmpty) return;
      _check();
      final left = await server.save([
        for (final key in batch)
          (key: key, data: items[key]!.data, changedAt: items[key]!.changedAt),
      ]);
      refused = refused || left.isNotEmpty;
      final saved = {
        for (final key in batch)
          if (!left.contains(key))
            key: ShadowItem(
              data: items[key]!.data,
              base: items[key]!.data,
              changedAt: items[key]!.changedAt,
            ),
      };
      await shadow.save(saved);
      items.addAll(saved);
      batch = [];
      bytes = 0;
    }

    for (final MapEntry(:key, :value) in items.entries.toList()) {
      if (!value.pending || !sourceOf.containsKey(key.kind)) continue;
      final size = utf8.encode(canonicalJson(value.data)).length;
      if (size > maxItemBytes || key.item.length > 200) continue;
      if (batch.length == _uploadItems || bytes + size > _uploadBytes) {
        await send();
      }
      batch.add(key);
      bytes += size;
    }
    await send();
    return refused;
  }

  /// Takes [kind] out of the account. The phone keeps its own.
  Future<void> forget(String kind) async {
    await server.forget(kind);
    await shadow.forget(kind);
  }
}
