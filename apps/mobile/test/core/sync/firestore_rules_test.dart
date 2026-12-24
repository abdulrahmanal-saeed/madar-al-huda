// The security rules and the app's own client against Google's emulator:
//   cd firebase && firebase emulators:exec --only firestore --project demo-madar \
//     "cd ../apps/mobile && flutter test test/core/sync/firestore_rules_test.dart"
// Without the emulator there is nothing to ask, so the tests are skipped.
@TestOn('vm')
library;

import 'dart:convert';
import 'dart:io';
import 'dart:math';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:madar_al_huda/core/auth/account_auth.dart';
import 'package:madar_al_huda/core/sync/firestore_sync_server.dart';
import 'package:madar_al_huda/core/sync/sync_engine.dart';
import 'package:madar_al_huda/core/sync/sync_item.dart';
import 'package:madar_al_huda/core/sync/sync_server.dart';
import 'package:madar_al_huda/core/sync/sync_shadow.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

final _host = Platform.environment['FIRESTORE_EMULATOR_HOST'];
const _root = 'projects/demo-madar/databases/(default)/documents';

/// A signed-in phone. The emulator takes tokens that nobody signed.
class _Phone extends Fake implements AccountAuth {
  _Phone(this.uid, {this.confirmed = true, DateTime? signedIn})
    : signedIn = signedIn ?? DateTime.now();

  final String uid;
  final bool confirmed;
  final DateTime signedIn;
  bool deleted = false;

  @override
  AccountUser get currentUser => AccountUser(id: uid, confirmed: confirmed);

  @override
  Future<String> token({bool fresh = false}) async {
    String part(Object value) =>
        base64Url.encode(utf8.encode(jsonEncode(value))).replaceAll('=', '');
    int seconds(DateTime time) => time.millisecondsSinceEpoch ~/ 1000;
    final now = DateTime.now();
    return '${part({'alg': 'none', 'typ': 'JWT'})}.${part({
      'iss': 'https://securetoken.google.com/demo-madar',
      'aud': 'demo-madar',
      'sub': uid,
      'user_id': uid,
      'email': '$uid@example.com',
      'email_verified': confirmed,
      'auth_time': seconds(signedIn),
      'iat': seconds(now),
      'exp': seconds(now.add(const Duration(hours: 1))),
      'firebase': {'sign_in_provider': 'password', 'identities': <String, Object?>{}},
    })}.';
  }

  @override
  Future<void> delete() async => deleted = true;

  FirestoreSyncServer server() => FirestoreSyncServer(
    project: 'demo-madar',
    auth: this,
    origin: Uri.parse('http://$_host'),
  );
}

Future<int> _ask(_Phone? phone, String path, [Object? body]) async {
  final uri = Uri.parse('http://$_host/v1/$path');
  final headers = {
    if (phone != null) 'Authorization': 'Bearer ${await phone.token()}',
    'Content-Type': 'application/json',
  };
  final answer = body == null
      ? await http.get(uri, headers: headers)
      : await http.post(uri, headers: headers, body: jsonEncode(body));
  return answer.statusCode;
}

String _id(String kind, String item) =>
    '$kind.${base64Url.encode(utf8.encode(item)).replaceAll('=', '')}';

/// One item as a client of someone's own making could send it.
Map<String, Object?> _write(
  String uid, {
  String kind = 'note',
  String item = 'one',
  String? id,
  Object? data = const {'stringValue': '1'},
  Object? changedAt,
  Object? rev = const {'integerValue': '1'},
  Map<String, Object?> more = const {},
}) => {
  'update': {
    'name': '$_root/users/$uid/progress/${id ?? _id(kind, item)}',
    'fields': {
      'kind': {'stringValue': kind},
      'item': {'stringValue': item},
      'data': ?data,
      'changedAt':
          changedAt ??
          {'timestampValue': DateTime.now().toUtc().toIso8601String()},
      'rev': ?rev,
      ...more,
    },
  },
};

Map<String, Object?> _counter(String uid, Object rev, [Object? more]) => {
  'update': {
    'name': '$_root/users/$uid',
    'fields': {
      'rev': rev is int ? {'integerValue': '$rev'} : rev,
      'more': ?more,
    },
  },
};

Future<int> _commit(_Phone? phone, List<Object> writes) =>
    _ask(phone, '$_root:commit', {'writes': writes});

SyncKey _key(String item, [String kind = 'note']) => (kind: kind, item: item);

Upload _up(String item, Object? data, {DateTime? at, String kind = 'note'}) =>
    (key: _key(item, kind), data: data, changedAt: at ?? DateTime.now());

class _Notes implements SyncSource {
  final notes = <String, Object?>{};

  @override
  Set<String> get kinds => const {'note'};

  @override
  Future<Map<SyncKey, LocalItem>> read() async => {
    for (final MapEntry(:key, :value) in notes.entries)
      _key(key): (data: value, changedAt: null),
  };

  @override
  Future<void> write(Map<SyncKey, SyncChange> changes) async {
    for (final MapEntry(:key, :value) in changes.entries) {
      value.data == null
          ? notes.remove(key.item)
          : notes[key.item] = value.data;
    }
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

void main() {
  // The emulator lets a step read any number of other documents. Google stops
  // at 20, and a first upload has 200 items.
  test('the rule of an item reads no other document', () {
    final rules = File('../../firebase/firestore.rules').readAsStringSync();
    final item = rules.substring(rules.indexOf('match /progress/{id}'));
    expect(item, isNot(matches(RegExp(r'\b(get|getAfter|exists)\('))));
  });

  final seed = Random().nextInt(1 << 32);
  var next = 0;
  String someone() => 'u$seed-${next++}';

  group(
    'the account in Firestore',
    skip: _host == null ? 'needs the Firestore emulator' : null,
    () {
      test('keeps items and gives them back in order', () async {
        final server = _Phone(someone()).server();
        expect(await server.changesAfter(0), isEmpty);
        final at = DateTime.utc(2026, 12, 1, 5, 6, 7, 89, 123);
        expect(
          await server.save([
            _up('day/2026-12-01', {
              'counts': {'a/b.c': 3},
              'list': [
                [1, 2],
                'سُبْحَانَ اللَّه',
              ],
              'half': 1.5,
            }, at: at),
            _up('غرفة / ${'م' * 190}', true),
            _up('gone', null),
          ]),
          isEmpty,
        );
        final all = await server.changesAfter(0);
        expect(all.map((row) => row.rev), [1, 2, 3]);
        expect(all.first.key, _key('day/2026-12-01'));
        expect(all.first.changedAt, at);
        expect(
          canonicalJson(all.first.data),
          canonicalJson({
            'half': 1.5,
            'list': [
              [1, 2],
              'سُبْحَانَ اللَّه',
            ],
            'counts': {'a/b.c': 3},
          }),
        );
        expect(all[1].key.item, startsWith('غرفة / '));
        expect(all[1].data, isTrue);
        expect(all[2].data, isNull);
        expect((await server.changesAfter(2)).single.key, _key('gone'));
      });

      test('the later change stays, and the earlier is told so', () async {
        final server = _Phone(someone()).server();
        final now = DateTime.now().toUtc();
        final before = now.subtract(const Duration(minutes: 2));
        await server.save([_up('a', 'new', at: now), _up('b', 'b', at: now)]);
        expect(
          await server.save([
            _up('a', 'old', at: before),
            _up('c', 'c', at: before),
          ]),
          {_key('a')},
        );
        expect(await server.save([_up('a', 'old', at: before)]), {_key('a')});
        // The same moment again is taken: a phone may send twice.
        expect(await server.save([_up('b', 'b2', at: now)]), isEmpty);
        final all = await server.changesAfter(0);
        expect(
          {for (final row in all) row.key.item: row.data},
          {'a': 'new', 'b': 'b2', 'c': 'c'},
        );
        expect(all.map((row) => row.rev).toSet(), hasLength(3));
      });

      test(
        'a phone whose clock is years ahead does not win for good',
        () async {
          final server = _Phone(someone()).server();
          await server.save([_up('a', 'wrong clock', at: DateTime.utc(2040))]);
          final kept = (await server.changesAfter(0)).single.changedAt;
          expect(
            kept.difference(DateTime.now().toUtc()).inMinutes,
            inInclusiveRange(3, 5),
          );
        },
      );

      test('a full upload of 200 items is one step', () async {
        final server = _Phone(someone()).server();
        final watch = Stopwatch()..start();
        for (var page = 0; page < 3; page++) {
          await server.save([
            for (var i = 0; i < 200; i++) _up('$page/$i', 'x' * 1900),
          ]);
        }
        expect(watch.elapsed, lessThan(const Duration(seconds: 20)));
        final first = await server.changesAfter(0);
        expect(first, hasLength(pullPage));
        final rest = await server.changesAfter(first.last.rev);
        expect(rest, hasLength(100));
        expect(rest.last.rev, 600);
      });

      test('two phones saving at once skip nothing', () async {
        final uid = someone();
        final one = _Phone(uid).server(), two = _Phone(uid).server();
        await Future.wait([
          for (var i = 0; i < 4; i++) ...[
            one.save([_up('one$i', i), _up('both', 'one$i')]),
            two.save([_up('two$i', i)]),
          ],
        ]);
        final all = await one.changesAfter(0);
        expect(all, hasLength(9));
        expect(all.map((row) => row.rev).toSet(), hasLength(9));
      });

      test('taking one kind out leaves the rest', () async {
        final server = _Phone(someone()).server();
        await server.save([
          for (var i = 0; i < 3; i++) _up('$i', i, kind: 'excuse'),
          _up('stays', 1),
        ]);
        await server.forget('excuse');
        expect((await server.changesAfter(0)).single.key, _key('stays'));
      });

      test('two phones agree through the engine', () async {
        sqfliteFfiInit();
        final uid = someone();
        final phones = <(SyncEngine, _Notes)>[];
        for (var i = 0; i < 2; i++) {
          final notes = _Notes();
          final folder = await Directory.systemTemp.createTemp('rules');
          final shadow = await SyncShadow.open(
            databaseFactoryFfiNoIsolate,
            '${folder.path}/s.db',
          );
          addTearDown(() async {
            await shadow.close();
            await folder.delete(recursive: true);
          });
          final engine = SyncEngine(
            shadow: shadow,
            server: _Phone(uid).server(),
            sources: [notes],
          );
          await engine.adopt(uid);
          phones.add((engine, notes));
        }
        final [(first, a), (second, b)] = phones;
        a.notes['x'] = 'from one';
        b.notes['y'] = 'from two';
        await first.sync();
        await second.sync();
        await first.sync();
        expect(a.notes, {'x': 'from one', 'y': 'from two'});
        expect(b.notes, a.notes);
        a.notes.remove('y');
        await first.sync();
        await second.sync();
        expect(b.notes, {'x': 'from one'});
      });

      test(
        'deleting takes everything, and another phone cannot put it back',
        () async {
          final uid = someone();
          final early = DateTime.now().subtract(const Duration(minutes: 30));
          final here = _Phone(uid, signedIn: early);
          final other = _Phone(uid, signedIn: early);
          await here.server().save([_up('a', 1), _up('b', 2)]);
          await here.server().deleteAccount();
          expect(here.deleted, isTrue);
          expect(await here.server().changesAfter(0), isEmpty);
          await expectLater(
            other.server().save([_up('a', 1)]),
            throwsA(isA<FirestoreException>()),
          );
          expect(await other.server().changesAfter(0), isEmpty);
          // The account was not deleted after all: signing in again opens it.
          final again = _Phone(
            uid,
            signedIn: DateTime.now().add(const Duration(seconds: 2)),
          );
          await again.server().save([_up('c', 3)]);
          expect((await again.server().changesAfter(0)).single.rev, 3);
          // An account that never kept anything can be deleted too.
          final empty = _Phone(someone(), confirmed: false);
          await empty.server().deleteAccount();
          expect(empty.deleted, isTrue);
        },
      );

      group('refuses', () {
        late String uid;
        late _Phone owner, stranger;
        setUp(() async {
          uid = someone();
          owner = _Phone(uid);
          stranger = _Phone(someone());
          await owner.server().save([_up('one', 'mine')]);
        });

        test('everyone but the owner', () async {
          final item = '$_root/users/$uid/progress/${_id('note', 'one')}';
          for (final who in [null, stranger]) {
            expect(await _ask(who, item), 403);
            expect(await _ask(who, '$_root/users/$uid'), 403);
            expect(await _ask(who, '$_root/users/$uid/progress'), 403);
            expect(await _ask(who, '$_root/users'), 403);
            expect(
              await _ask(who, '$_root:runQuery', {
                'structuredQuery': {
                  'from': [
                    {'collectionId': 'progress', 'allDescendants': true},
                  ],
                },
              }),
              403,
            );
            expect(
              await _commit(who, [
                _counter(uid, 2),
                _write(uid, rev: const {'integerValue': '2'}),
              ]),
              403,
            );
            expect(
              await _commit(who, [
                {'delete': item},
              ]),
              403,
            );
            expect(
              await _commit(who, [
                {'delete': '$_root/users/$uid'},
              ]),
              403,
            );
          }
          expect(await _ask(owner, item), 200);
          // Nor may the owner look around, or lose the count.
          expect(await _ask(owner, '$_root/users'), 403);
          expect(await _ask(owner, '$_root/settings/any'), 403);
          expect(
            await _commit(owner, [
              {'delete': '$_root/users/$uid'},
            ]),
            403,
          );
        });

        test('an address that was not confirmed', () async {
          final typo = _Phone(someone(), confirmed: false);
          await expectLater(
            typo.server().save([_up('a', 1)]),
            throwsA(isA<FirestoreException>()),
          );
        });

        test('anything that is not an item, new or changed', () async {
          Future<void> refused(String why, Map<String, Object?> write) async {
            expect(
              await _commit(owner, [_counter(uid, 2), write]),
              403,
              reason: why,
            );
          }

          const two = {'integerValue': '2'};
          for (final item in ['one', 'new']) {
            final long = 'x' * 65537;
            await refused(
              'long',
              _write(uid, item: item, rev: two, data: {'stringValue': long}),
            );
            await refused(
              'number',
              _write(uid, item: item, rev: two, data: {'integerValue': '1'}),
            );
            await refused(
              'no data',
              _write(uid, item: item, rev: two, data: null),
            );
            await refused('no rev', _write(uid, item: item, rev: null));
            await refused(
              'text for rev',
              _write(uid, item: item, rev: {'stringValue': '2'}),
            );
            await refused(
              'text for time',
              _write(
                uid,
                item: item,
                rev: two,
                changedAt: {'stringValue': '2026-12-01'},
              ),
            );
            await refused(
              'far ahead',
              _write(
                uid,
                item: item,
                rev: two,
                changedAt: {'timestampValue': '2040-01-01T00:00:00Z'},
              ),
            );
            await refused(
              'more',
              _write(
                uid,
                item: item,
                rev: two,
                more: {
                  'extra': {'stringValue': 'x'},
                },
              ),
            );
          }
          await refused('kind', _write(uid, kind: 'Note!', rev: two));
          await refused('empty item', _write(uid, item: '', rev: two));
          await refused('long item', _write(uid, item: 'x' * 201, rev: two));
          await refused('id', _write(uid, item: 'new', id: 'free', rev: two));
          await refused(
            'id of another kind',
            _write(uid, item: 'new', id: 'other.bmV3', rev: two),
          );
          await refused(
            'another item under this id',
            _write(uid, item: 'new', id: _id('note', 'one'), rev: two),
          );
          await refused(
            'earlier',
            _write(
              uid,
              rev: two,
              changedAt: {'timestampValue': '2026-01-01T00:00:00Z'},
            ),
          );
          // The same shape with nothing wrong is taken.
          expect(
            await _commit(owner, [_counter(uid, 2), _write(uid, rev: two)]),
            200,
          );
        });

        test('a number that was already given', () async {
          // Whatever comes with a refused count is refused with it.
          expect(
            await _commit(owner, [
              _counter(uid, 1),
              _write(uid, item: 'new', rev: const {'integerValue': '2'}),
            ]),
            403,
          );
          expect(await _commit(owner, [_counter(uid, 2), _write(uid)]), 403);
          expect(
            await _commit(owner, [
              _counter(uid, 2),
              _write(uid, item: 'new', rev: const {'integerValue': '0'}),
            ]),
            403,
          );
          expect(await _commit(owner, [_counter(uid, 1)]), 403);
          expect(await _commit(owner, [_counter(uid, 0)]), 403);
          expect(await _commit(owner, [_counter(uid, 502)]), 403);
          expect(
            await _commit(owner, [
              _counter(uid, const {'stringValue': '9'}),
            ]),
            403,
          );
          expect(
            await _commit(owner, [
              _counter(uid, 5, {'stringValue': 'x'}),
            ]),
            403,
          );
        });
      });
    },
  );
}
