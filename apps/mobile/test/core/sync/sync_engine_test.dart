import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/sync/sync_engine.dart';
import 'package:madar_al_huda/core/sync/sync_item.dart';
import 'package:madar_al_huda/core/sync/sync_server.dart';
import 'package:madar_al_huda/core/sync/sync_shadow.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/memory_sync_server.dart';

SyncKey k(String item) => (kind: 'note', item: item);

/// One phone's own notes.
class _Notes implements SyncSource {
  final notes = <String, Object?>{};
  bool readable = true;

  /// What an older version of the app cannot store.
  Object? cannotStore;

  @override
  Set<String> get kinds => const {'note'};

  @override
  Future<Map<SyncKey, LocalItem>?> read() async => readable
      ? {
          for (final MapEntry(:key, :value) in notes.entries)
            k(key): (data: value, changedAt: null),
        }
      : null;

  @override
  Future<void> write(Map<SyncKey, SyncChange> changes) async {
    for (final MapEntry(:key, :value) in changes.entries) {
      if (value.data == null) {
        notes.remove(key.item);
      } else if (value.data != cannotStore) {
        notes[key.item] = value.data;
      }
    }
  }

  @override
  Object? merge(
    SyncKey key, {
    required Object? base,
    required Object local,
    required Object remote,
    required bool localNewer,
  }) => local is List && remote is List
      ? (mergeSets<Object?>(
          base == null ? null : {...base as List},
          {...local},
          {...remote},
        ).toList()..sort((a, b) => '$a'.compareTo('$b')))
      : localNewer
      ? local
      : remote;
}

void main() {
  late Directory folder;
  late MemorySyncServer server;
  var now = DateTime.utc(2026, 12, 23, 12);
  final open = <SyncShadow>[];

  setUpAll(sqfliteFfiInit);
  setUp(() async {
    folder = await Directory.systemTemp.createTemp('sync');
    server = MemorySyncServer();
    now = DateTime.utc(2026, 12, 23, 12);
  });
  tearDown(() async {
    for (final shadow in open) {
      await shadow.close();
    }
    open.clear();
    await folder.delete(recursive: true);
  });

  Future<(SyncEngine, _Notes)> phone(
    String name, {
    bool Function()? allowed,
  }) async {
    final shadow = await SyncShadow.open(
      databaseFactoryFfiNoIsolate,
      '${folder.path}/$name.db',
    );
    open.add(shadow);
    final notes = _Notes();
    final engine = SyncEngine(
      shadow: shadow,
      server: server,
      sources: [notes],
      allowed: allowed,
      clock: () => now = now.add(const Duration(seconds: 1)),
    );
    await engine.adopt('me');
    return (engine, notes);
  }

  test('a run stops when the user is no longer the one it is for', () async {
    var same = true;
    final (engine, notes) = await phone('a', allowed: () => same);
    server.rows[k('theirs')] = (
      key: k('theirs'),
      data: 1,
      changedAt: now,
      rev: 1,
    );
    server.onPull = () => same = false;
    notes.notes['mine'] = 1;
    await expectLater(engine.sync(), throwsStateError);
    expect(server.rows.keys, [k('theirs')]);
    expect(notes.notes, {'mine': 1});
  });

  test('a second phone gets everything, removals included', () async {
    final (a, mine) = await phone('a');
    final (b, theirs) = await phone('b');
    mine.notes.addAll({'x': 1, 'y': 2});
    await a.sync();
    await b.sync();
    expect(theirs.notes, {'x': 1, 'y': 2});

    theirs.notes.remove('x');
    await b.sync();
    await a.sync();
    expect(mine.notes, {'y': 2});
    // Nothing more to say on either side.
    final rows = {...server.rows};
    await a.sync();
    await b.sync();
    expect(server.rows, rows);
  });

  test(
    'the later change of one item stays, even when it syncs first',
    () async {
      final (a, mine) = await phone('a');
      final (b, theirs) = await phone('b');
      mine.notes['x'] = 'old';
      await a.sync();
      await b.sync();
      mine.notes['x'] = 'earlier, offline';
      await a.scan();
      theirs.notes['x'] = 'later';
      await b.sync();
      await a.sync();
      await b.sync();
      expect((mine.notes['x'], theirs.notes['x']), ('later', 'later'));
    },
  );

  test('what each phone added is joined, and a removal is kept', () async {
    final (a, mine) = await phone('a');
    final (b, theirs) = await phone('b');
    mine.notes['set'] = ['a', 'b'];
    await a.sync();
    await b.sync();
    mine.notes['set'] = ['a', 'b', 'c'];
    theirs.notes['set'] = ['b', 'd'];
    await a.sync();
    await b.sync();
    await a.sync();
    expect(mine.notes['set'], ['b', 'c', 'd']);
    expect(theirs.notes['set'], ['b', 'c', 'd']);
  });

  test('progress from before signing in is added, never replaced', () async {
    final (a, mine) = await phone('a');
    final (b, theirs) = await phone('b');
    mine.notes['set'] = ['a'];
    theirs.notes.addAll({
      'set': ['b'],
      'only here': true,
    });
    await a.sync();
    await b.sync();
    await a.sync();
    expect(mine.notes, {
      'set': ['a', 'b'],
      'only here': true,
    });
    expect(theirs.notes, mine.notes);
  });

  test('a lost connection loses nothing and repeats nothing', () async {
    final (a, mine) = await phone('a');
    for (var i = 0; i < 450; i++) {
      mine.notes['n$i'] = i;
    }
    server.savesLeft = 1;
    await expectLater(a.sync(), throwsStateError);
    expect(server.rows, hasLength(200));
    server.savesLeft = null;
    await a.sync();
    expect(server.rows, hasLength(450));
    expect(
      server.rows.values.map((row) => row.rev).reduce((x, y) => x > y ? x : y),
      450,
    );
    final (b, theirs) = await phone('b');
    await b.sync();
    expect(theirs.notes, mine.notes);
  });

  test('a file that cannot be read is not a removal', () async {
    final (a, mine) = await phone('a');
    mine.notes['x'] = 1;
    await a.sync();
    mine.readable = false;
    await a.sync();
    expect(server.rows[k('x')]!.data, 1);
  });

  test('an older version does not remove what it cannot store', () async {
    final (a, mine) = await phone('a');
    final (b, theirs) = await phone('b');
    theirs.cannotStore = 'from a newer version';
    mine.notes['x'] = 'from a newer version';
    await a.sync();
    await b.sync();
    await b.sync();
    expect(theirs.notes, isEmpty);
    expect(server.rows[k('x')]!.data, 'from a newer version');
  });

  test('another account starts from nothing agreed', () async {
    final (a, mine) = await phone('a');
    mine.notes['x'] = 1;
    await a.sync();
    server.rows.clear();
    await a.adopt('someone else');
    await a.sync();
    // Added to the new account; its emptiness removed nothing here.
    expect(mine.notes, {'x': 1});
    expect(server.rows[k('x')]!.data, 1);
  });

  test('an item too large for the account stays on the phone', () async {
    final (a, mine) = await phone('a');
    mine.notes.addAll({'big': 'x' * SyncEngine.maxItemBytes, 'small': 1});
    await a.sync();
    expect(server.rows.keys, [k('small')]);
    expect(mine.notes, hasLength(2));
  });

  test('forgetting a kind leaves the phone as it was', () async {
    final (a, mine) = await phone('a');
    mine.notes['x'] = 1;
    await a.sync();
    await a.forget('note');
    expect(server.rows, isEmpty);
    expect(mine.notes, {'x': 1});
  });

  test('more than one page arrives whole', () async {
    final (a, mine) = await phone('a');
    for (var i = 0; i < pullPage + 20; i++) {
      mine.notes['n$i'] = i;
    }
    await a.sync();
    final (b, theirs) = await phone('b');
    await b.sync();
    expect(theirs.notes, hasLength(pullPage + 20));
  });
}
