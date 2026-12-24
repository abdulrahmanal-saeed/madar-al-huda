import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/auth/account_auth.dart';
import 'package:madar_al_huda/core/sync/firestore_sync_server.dart';

class _Auth extends Fake implements AccountAuth {
  @override
  AccountUser get currentUser => const AccountUser(id: 'me', confirmed: true);

  @override
  Future<String> token({bool fresh = false}) async => 'token';
}

const _account = 'projects/p/databases/(default)/documents/users/me';

/// Answers as Google does and the emulator does not: a signed-in user may not
/// open a transaction. [commits] are the answers to each commit in turn.
({FirestoreSyncServer server, List<(String, Map<String, Object?>)> asked})
_google(List<(int, String)> commits) {
  final asked = <(String, Map<String, Object?>)>[];
  var reads = 0, turn = 0;
  http.Response answer(int status, Object body) =>
      http.Response(jsonEncode(body), status);
  final client = MockClient((request) async {
    final path = request.url.path.split(':').last;
    asked.add((path, jsonDecode(request.body) as Map<String, Object?>));
    if (request.body.contains('ransaction')) {
      return answer(403, {
        'error': {'code': 403, 'status': 'PERMISSION_DENIED'},
      });
    }
    if (path == 'batchGet') {
      reads++;
      return answer(200, [
        {
          'found': {
            'name': _account,
            'fields': {
              'rev': {'integerValue': '${reads * 10}'},
            },
            'updateTime': '2026-12-24T12:00:0$reads.123456Z',
          },
          'readTime': '2026-12-24T12:30:00Z',
        },
        {
          'missing': '$_account/progress/note.YQ',
          'readTime': '2026-12-24T12:30:00Z',
        },
      ]);
    }
    final (status, reason) = commits[turn++];
    return answer(status, {
      if (status != 200) 'error': {'code': status, 'status': reason},
    });
  });
  return (
    server: FirestoreSyncServer(project: 'p', auth: _Auth(), client: client),
    asked: asked,
  );
}

final _items = [
  (
    key: (kind: 'note', item: 'a'),
    data: 1 as Object?,
    changedAt: DateTime.utc(2026, 12, 24),
  ),
];

void main() {
  test('writes only on what it read, without a transaction', () async {
    final (:server, :asked) = _google([(200, '')]);
    expect(await server.save(_items), isEmpty);
    expect(asked.map((request) => request.$1), ['batchGet', 'commit']);
    final writes = (asked.last.$2['writes']! as List)
        .cast<Map<String, Object?>>();
    expect(writes.map((write) => write['currentDocument']), [
      {'updateTime': '2026-12-24T12:00:01.123456Z'},
      {'exists': false},
    ]);
  });

  for (final answer in const [
    (400, 'FAILED_PRECONDITION'),
    (403, 'PERMISSION_DENIED'),
    (409, 'ALREADY_EXISTS'),
  ]) {
    test('reads again when another phone was first: ${answer.$2}', () async {
      final (:server, :asked) = _google([answer, (200, '')]);
      await server.save(_items);
      expect(asked.map((request) => request.$1), [
        'batchGet',
        'commit',
        'batchGet',
        'commit',
      ]);
      expect(jsonEncode(asked.last.$2), contains('"integerValue":"21"'));
    });
  }

  test('a request that is wrong is not sent again', () async {
    final (:server, :asked) = _google([(400, 'INVALID_ARGUMENT')]);
    await expectLater(
      server.save(_items),
      throwsA(
        isA<FirestoreException>().having(
          (error) => error.reason,
          'reason',
          'INVALID_ARGUMENT',
        ),
      ),
    );
    expect(asked, hasLength(2));
  });
}
