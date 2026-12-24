import 'dart:async';
import 'dart:convert';
import 'dart:math' as math;

import 'package:http/http.dart' as http;

import '../auth/account_auth.dart';
import 'sync_item.dart';
import 'sync_server.dart';

class FirestoreException implements Exception {
  const FirestoreException(this.status);

  final int status;

  @override
  String toString() => 'FirestoreException($status)';
}

/// The account's copy in Cloud Firestore, through its web interface: that one
/// reads and saves a whole page of items in one request. `firestore.rules`
/// says what is stored and refuses anyone but its owner.
class FirestoreSyncServer implements SyncServer {
  FirestoreSyncServer({
    required String project,
    required this.auth,
    http.Client? client,
    Uri? origin,
  }) : _root = 'projects/$project/databases/(default)/documents',
       _origin = origin ?? Uri.https('firestore.googleapis.com'),
       _client = client ?? http.Client();

  final AccountAuth auth;
  final String _root;
  final Uri _origin;
  final http.Client _client;

  static const _patience = Duration(seconds: 30);
  static const _tries = 5;

  /// A phone with a wrong clock must not win over every later change.
  static const _ahead = Duration(minutes: 5);

  String get _account {
    final user = auth.currentUser ?? (throw StateError('Not signed in'));
    return '$_root/users/${user.id}';
  }

  static String _id(SyncKey key) =>
      '${key.kind}.${base64Url.encode(utf8.encode(key.item)).replaceAll('=', '')}';

  Future<Object?> _post(String path, Map<String, Object?> body) async {
    Future<http.Response> send({required bool fresh}) async => _client
        .post(
          _origin.replace(path: '/v1/$path'),
          headers: {
            'Authorization': 'Bearer ${await auth.token(fresh: fresh)}',
            'Content-Type': 'application/json',
          },
          body: jsonEncode(body),
        )
        .timeout(_patience);
    var response = await send(fresh: false);
    if (response.statusCode == 401) response = await send(fresh: true);
    if (response.statusCode != 200) {
      throw FirestoreException(response.statusCode);
    }
    return jsonDecode(utf8.decode(response.bodyBytes));
  }

  @override
  Future<List<RemoteItem>> changesAfter(int rev) async {
    final rows = await _query({
      'where': _where('rev', 'GREATER_THAN', {'integerValue': '$rev'}),
      'orderBy': [
        {
          'field': {'fieldPath': 'rev'},
          'direction': 'ASCENDING',
        },
      ],
    });
    return [
      for (final row in rows)
        if (row['fields'] case final Map<String, Object?> fields)
          (
            key: (kind: _text(fields, 'kind')!, item: _text(fields, 'item')!),
            data: switch (_text(fields, 'data')) {
              null => null,
              final data => jsonDecode(data),
            },
            changedAt: _time(fields, 'changedAt')!,
            rev: _number(fields, 'rev'),
          ),
    ];
  }

  /// The account's documents that match, at most [pullPage].
  Future<List<Map<String, Object?>>> _query(Map<String, Object?> query) async {
    final answer = await _post('$_account:runQuery', {
      'structuredQuery': {
        'from': [
          {'collectionId': 'progress'},
        ],
        'limit': pullPage,
        ...query,
      },
    });
    return [
      for (final row in (answer! as List).cast<Map<String, Object?>>())
        if (row['document'] case final Map<String, Object?> document) document,
    ];
  }

  @override
  Future<Set<SyncKey>> save(List<Upload> items) async {
    if (items.isEmpty) return const {};
    for (var attempt = 1; ; attempt++) {
      try {
        return await _save(items);
      } on FirestoreException catch (error) {
        // Another phone of theirs was saving at the same moment.
        if (error.status != 409 || attempt == _tries) rethrow;
        await Future<void>.delayed(
          Duration(milliseconds: 150 * attempt + math.Random().nextInt(250)),
        );
      }
    }
  }

  Future<Set<SyncKey>> _save(List<Upload> items) async {
    final account = _account;
    final names = {
      for (final item in items) '$account/progress/${_id(item.key)}': item,
    };
    final answer = await _post('$_root:batchGet', {
      'documents': [account, ...names.keys],
      'mask': {
        'fieldPaths': ['rev', 'changedAt'],
      },
      'newTransaction': {'readWrite': <String, Object?>{}},
    });
    String? transaction;
    DateTime? now;
    final known = <String, Map<String, Object?>>{};
    for (final row in (answer! as List).cast<Map<String, Object?>>()) {
      transaction ??= row['transaction'] as String?;
      if (row['readTime'] case final String time) now ??= DateTime.parse(time);
      if (row['found'] case final Map<String, Object?> found) {
        known[found['name']! as String] =
            (found['fields'] as Map<String, Object?>?) ?? const {};
      }
    }
    final latest = (now ?? DateTime.now().toUtc()).add(_ahead);
    var rev = switch (known[account]) {
      final counter? => _number(counter, 'rev'),
      null => 0,
    };
    final refused = <SyncKey>{};
    final writes = <Map<String, Object?>>[];
    for (final MapEntry(key: name, value: item) in names.entries) {
      final asked = item.changedAt.toUtc();
      final changedAt = asked.isAfter(latest) ? latest : asked;
      final before = known[name];
      if (before != null && changedAt.isBefore(_time(before, 'changedAt')!)) {
        refused.add(item.key);
        continue;
      }
      writes.add({
        'update': {
          'name': name,
          'fields': {
            'kind': {'stringValue': item.key.kind},
            'item': {'stringValue': item.key.item},
            'data': item.data == null
                ? {'nullValue': null}
                : {'stringValue': jsonEncode(item.data)},
            'changedAt': {'timestampValue': changedAt.toIso8601String()},
            'rev': {'integerValue': '${++rev}'},
          },
        },
      });
    }
    if (writes.isEmpty) {
      await _post('$_root:rollback', {'transaction': transaction});
      return refused;
    }
    await _post('$_root:commit', {
      'transaction': transaction,
      'writes': [
        {
          'update': {
            'name': account,
            'fields': {
              'rev': {'integerValue': '$rev'},
            },
          },
        },
        ...writes,
      ],
    });
    return refused;
  }

  @override
  Future<void> forget(String kind) =>
      _remove(where: _where('kind', 'EQUAL', {'stringValue': kind}));

  Future<void> _remove({Map<String, Object?>? where}) async {
    while (true) {
      final rows = await _query({
        'select': {
          'fields': [
            {'fieldPath': '__name__'},
          ],
        },
        'where': ?where,
      });
      if (rows.isEmpty) return;
      await _post('$_root:commit', {
        'writes': [
          for (final row in rows) {'delete': row['name']},
        ],
      });
    }
  }

  @override
  Future<void> deleteAccount() async {
    // Closed first: another phone that is still signed in cannot put anything
    // back while, or after, the rest is deleted.
    await _post('$_root:commit', {
      'writes': [
        {
          'update': {'name': _account, 'fields': <String, Object?>{}},
          'updateMask': {'fieldPaths': <String>[]},
          'updateTransforms': [
            {
              'fieldPath': 'rev',
              'increment': {'integerValue': '0'},
            },
            {'fieldPath': 'closed', 'setToServerValue': 'REQUEST_TIME'},
          ],
        },
      ],
    });
    await _remove();
    await auth.delete();
  }
}

Map<String, Object?> _where(
  String field,
  String op,
  Map<String, Object?> value,
) => {
  'fieldFilter': {
    'field': {'fieldPath': field},
    'op': op,
    'value': value,
  },
};

Object? _value(Map<String, Object?> fields, String name, String type) =>
    (fields[name] as Map<String, Object?>?)?[type];

String? _text(Map<String, Object?> fields, String name) =>
    _value(fields, name, 'stringValue') as String?;

int _number(Map<String, Object?> fields, String name) =>
    int.parse('${_value(fields, name, 'integerValue') ?? 0}');

DateTime? _time(Map<String, Object?> fields, String name) =>
    switch (_value(fields, name, 'timestampValue')) {
      final String time => DateTime.parse(time).toUtc(),
      _ => null,
    };
