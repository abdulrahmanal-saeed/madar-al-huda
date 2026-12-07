import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/core/content/partitioned_library.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/features/academy/data/academy_cache.dart';
import 'package:madar_al_huda/features/academy/data/academy_data.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_lesson_state.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_offline_card.dart';
import 'package:madar_al_huda/features/downloads/data/download_usage.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

// Synthetic content only.
Map<String, Object?> feed(List<String> lessonIds) => {
  'catalog': {
    'levels': {
      'FND': {'AQD': lessonIds},
    },
  },
  'lessons': {
    'FND': {
      'AQD': {
        for (final id in lessonIds)
          id: {
            'revision': 1,
            'lesson': {
              'id': id,
              'title': {'ar': 'د', 'en': 'L $id'},
              'blocks': [],
            },
          },
      },
    },
  },
};

String sha(List<int> d) => sha256.convert(d).toString();

class FakeServer {
  FakeServer(this.dir);
  final Directory dir;
  var online = true;
  var corrupt = false;
  var version = 1;
  var feedValue = feed(['FND-AQD-01']);
  final chunks = <String, List<int>>{};
  List<Map<String, Object?>> entries = [];

  void publish(Map<String, Object?> value) {
    version++;
    feedValue = value;
    chunks.clear();
    entries = [];
    void add(List<String> path, Object? data) {
      final bytes = utf8.encode(jsonEncode(data));
      final digest = sha(bytes);
      chunks[digest] = bytes;
      entries.add({
        'id': sha(utf8.encode(jsonEncode(path))),
        'path': path,
        'bytes': bytes.length,
        'hash': digest,
        'parts': [digest],
      });
    }

    add(['catalog'], value['catalog']);
    final lessons = (value['lessons']! as Map)['FND']! as Map;
    if ((lessons['AQD']! as Map).isNotEmpty) {
      add(['lessons', 'FND', 'AQD'], lessons['AQD']);
    }
  }

  MockClient get client => MockClient((r) async {
    if (!online) throw http.ClientException('offline');
    final q = r.url.queryParameters;
    if (q['feed'] == 'academy-manifest') {
      final etag = '"$version"';
      if (r.headers['if-none-match'] == etag) return http.Response('', 304);
      return http.Response(
        jsonEncode({
          'protocol': 2,
          'partBytes': PartitionedLibrary.partBytes,
          'bytes': entries.fold<int>(0, (s, e) => s + (e['bytes']! as int)),
          'sections': entries,
        }),
        200,
        headers: {'content-type': 'application/json', 'etag': etag},
      );
    }
    final data = chunks[q['hash']]!;
    return http.Response(
      jsonEncode({
        'data': base64Encode(corrupt ? [0] : data),
      }),
      200,
      headers: {'content-type': 'application/json'},
    );
  });
}

/// Real file IO needs the real event loop between the widget tree's steps.
Future<void> settle(WidgetTester tester) async {
  for (var i = 0; i < 10; i++) {
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 30)),
    );
    await tester.pump();
  }
}

class _Host extends StatelessWidget {
  const _Host();

  @override
  Widget build(BuildContext context) => const MaterialApp(
    localizationsDelegates: AppLocalizations.localizationsDelegates,
    supportedLocales: AppLocalizations.supportedLocales,
    locale: Locale('en'),
    home: Scaffold(body: AcademyOfflineCard()),
  );
}

void main() {
  late Directory dir;
  late FakeServer server;
  late AcademyCache cache;

  setUp(() async {
    dir = await Directory.systemTemp.createTemp('academy-offline');
    server = FakeServer(dir)..publish(feed(['FND-AQD-01']));
    cache = AcademyCache(() async => dir);
  });
  tearDown(() => dir.delete(recursive: true));

  Future<AcademyCatalog> load() {
    final client = server.client;
    addTearDown(client.close);
    return academyFeedFor(
      HostedFeed(client, () async => dir),
      url: Uri.https('example.test', '/admin/'),
      cache: cache,
    ).load<AcademyCatalog>(
      decode: AcademyCatalog.fromFeed,
      fallback: () async => AcademyCatalog.empty,
    );
  }

  List<String> files() =>
      dir.listSync().map((e) => e.uri.pathSegments.last).toList()..sort();

  group('offline copy', () {
    test('after one load the catalog opens with no connection', () async {
      expect((await load()).lessons.keys, ['FND-AQD-01']);
      server.online = false;
      expect((await load()).lessons.keys, ['FND-AQD-01']);
    });

    test('with nothing saved and no connection the catalog is empty', () async {
      server.online = false;
      expect((await load()).isEmpty, isTrue);
    });

    test('a corrupted update keeps the last good copy and its parts', () async {
      await load();
      final before = files();
      server.publish(feed(['FND-AQD-01', 'FND-AQD-02']));
      server.corrupt = true;
      expect((await load()).lessons.keys, ['FND-AQD-01']);
      expect(files().where((f) => before.contains(f)), before);
    });

    test('a complete new snapshot drops parts it no longer uses', () async {
      await load();
      expect(files().where((f) => f.contains('-part-')), hasLength(2));
      // Every lesson was withdrawn: the lessons section disappears.
      server.publish(feed([]));
      expect((await load()).isEmpty, isTrue);
      expect(files().where((f) => f.contains('-part-')), hasLength(1));
    });

    test(
      'a changed section reuses its cache slot, so nothing piles up',
      () async {
        await load();
        server.publish(feed(['FND-AQD-01', 'FND-AQD-02']));
        expect((await load()).lessons.keys, ['FND-AQD-01', 'FND-AQD-02']);
        expect(files().where((f) => f.contains('-part-')), hasLength(2));
        server.online = false;
        expect((await load()).lessons.length, 2);
      },
    );
  });

  group('cache management', () {
    test(
      'size counts only the Academy copy; clear removes only that',
      () async {
        await load();
        File('${dir.path}/madar-library-v2.json').writeAsStringSync('{}');
        File('${dir.path}/academy_user.db').writeAsStringSync('progress');
        expect(await cache.sizeBytes(), greaterThan(0));
        final removed = await cache.clear();
        expect(removed, greaterThan(0));
        expect(await cache.sizeBytes(), 0);
        expect(files(), ['academy_user.db', 'madar-library-v2.json']);
      },
    );

    test('prune keeps named parts and the manifest', () async {
      File('${dir.path}/madar-academy-v2.json').writeAsStringSync('{}');
      File('${dir.path}/madar-academy-part-a-0.json').writeAsStringSync('{}');
      File('${dir.path}/madar-academy-part-b-0.json').writeAsStringSync('{}');
      expect(await cache.pruneParts({'madar-academy-part-a-0'}), 1);
      expect(files(), ['madar-academy-part-a-0.json', 'madar-academy-v2.json']);
    });

    test('the download center does not count it as library data', () async {
      File('${dir.path}/madar-academy-v2.json').writeAsStringSync('x' * 500);
      File('${dir.path}/madar-library-v2.json').writeAsStringSync('y' * 100);
      final container = ProviderContainer(
        overrides: [downloadRootProvider.overrideWithValue(() async => dir)],
      );
      addTearDown(container.dispose);
      expect((await container.read(downloadUsageProvider.future)).library, 100);
      expect(await container.read(academyCacheProvider).sizeBytes(), 500);
    });
  });

  group('revisions and withdrawal', () {
    final lesson = AcademyCatalog.fromFeed({
      ...feed(['FND-AQD-01']),
      'lessons': {
        'FND': {
          'AQD': {
            'FND-AQD-01': {
              'revision': 3,
              'lesson': {
                'id': 'FND-AQD-01',
                'title': {'ar': 'د'},
                'blocks': [],
              },
            },
          },
        },
      },
    }).lessons['FND-AQD-01']!;

    test('a lesson is updated only when read at an older revision', () {
      expect(
        academyLessonUpdated((revision: 2, completed: true), lesson),
        isTrue,
      );
      expect(
        academyLessonUpdated((revision: 3, completed: false), lesson),
        isFalse,
      );
      expect(academyLessonUpdated(null, lesson), isFalse);
    });

    test(
      'withdrawal removes review cards but keeps progress and results',
      () async {
        sqfliteFfiInit();
        final store = await AcademyUserStore.open(
          databaseFactoryFfiNoIsolate,
          '${dir.path}/u.db',
        );
        addTearDown(store.close);
        final now = DateTime.utc(2026, 12, 7);
        await store.completeLesson('FND-AQD-01', revision: 1, now: now);
        await store.completeLesson('FND-AQD-02', revision: 1, now: now);
        await store.syncLessonCards('FND-AQD-01', ['FND-AQD-01-F01'], now: now);
        await store.syncLessonCards('FND-AQD-02', ['FND-AQD-02-F01'], now: now);
        // FND-AQD-02 was withdrawn.
        expect(await store.removeCardsOutside({'FND-AQD-01'}), 1);
        expect(await store.card('FND-AQD-02-F01'), isNull);
        expect(await store.card('FND-AQD-01-F01'), isNotNull);
        expect((await store.allLessonProgress()).keys, {
          'FND-AQD-01',
          'FND-AQD-02',
        });
      },
    );
  });

  group('download center card', () {
    testWidgets('shows the size and deletes only the copy after confirming', (
      tester,
    ) async {
      File('${dir.path}/madar-academy-v2.json').writeAsStringSync('x' * 2048);
      File('${dir.path}/academy_user.db').writeAsStringSync('progress');
      await tester.pumpWidget(
        ProviderScope(
          overrides: [downloadRootProvider.overrideWithValue(() async => dir)],
          child: const _Host(),
        ),
      );
      await settle(tester);
      expect(find.textContaining('Saved copy: 2'), findsOneWidget);
      await tester.tap(find.byKey(AcademyOfflineCard.clearKey));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Delete saved copy').last);
      await settle(tester);
      expect(files(), ['academy_user.db']);
    });
  });
}
