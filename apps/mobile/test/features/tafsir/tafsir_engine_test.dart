import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/tafsir/data/tafsir_repository.dart';
import 'package:madar_al_huda/features/tafsir/data/tafsir_store.dart';
import 'package:madar_al_huda/features/tafsir/domain/tafsir_models.dart';
import 'package:sqflite/sqflite.dart' as sqflite;
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

late DatabaseFactory factory;

Future<String> buildDatabase(Directory folder, {String suffix = ''}) async {
  final path = '${folder.path}/source$suffix.db';
  final db = await factory.openDatabase(
    path,
    options: OpenDatabaseOptions(
      version: 1,
      onCreate: (db, _) async {
        await db.execute(
          'CREATE TABLE tafsir (ayah_key TEXT, group_ayah_key TEXT, '
          'from_ayah TEXT, to_ayah TEXT, ayah_keys TEXT, text TEXT)',
        );
        await db.insert('tafsir', {
          'ayah_key': '1:1',
          'group_ayah_key': '1:1',
          'from_ayah': '1:1',
          'to_ayah': '1:2',
          'ayah_keys': '1:1,1:2',
          'text':
              '<div class=ar><p>الْحَمْدُ لِلَّهِ رَبِّ الْعَالَمِينَ '
              '$suffix</p><p>الرحمن الرحيم</p></div>',
        });
        await db.insert('tafsir', {
          'ayah_key': '1:2',
          'group_ayah_key': '1:1',
          'from_ayah': '',
          'to_ayah': '',
          'ayah_keys': '',
          'text': '',
        });
        await db.insert('tafsir', {
          'ayah_key': '1:3',
          'group_ayah_key': '1:3',
          'from_ayah': '1:3',
          'to_ayah': '1:3',
          'ayah_keys': '1:3',
          'text': '<p>مَالِكِ يَوْمِ الدِّينِ</p>',
        });
        await db.insert('tafsir', {
          'ayah_key': '2:255',
          'group_ayah_key': '2:255',
          'from_ayah': '2:255',
          'to_ayah': '2:255',
          'ayah_keys': '2:255',
          'text': '<p>اللَّهُ لَا إِلَٰهَ إِلَّا هُوَ الْحَيُّ الْقَيُّومُ</p>',
        });
        await db.insert('tafsir', {
          'ayah_key': '114:6',
          'group_ayah_key': '114:1',
          'from_ayah': '',
          'to_ayah': '',
          'ayah_keys': '',
          'text': '',
        });
      },
    ),
  );
  await db.close();
  return path;
}

void main() {
  late Directory root;
  late TafsirPaths paths;

  setUpAll(() {
    sqfliteFfiInit();
    factory = databaseFactoryFfiNoIsolate;
    sqflite.databaseFactory = factory;
  });

  setUp(() async {
    root = await Directory.systemTemp.createTemp('tafsir-engine-');
    paths = TafsirPaths(Directory('${root.path}/tafsir'));
    await paths.ensure();
  });

  tearDown(() async {
    if (await root.exists()) await root.delete(recursive: true);
  });

  Future<InstalledTafsir> installFixture({
    String version = '1.0.0',
    String marker = 'one',
    String? sha,
    String overridesSha = '',
    bool removePrevious = false,
    Map<String, Object?>? overrides,
  }) async {
    if (removePrevious) {
      final previous = Directory('${paths.installed.path}/ar-ibn-kathir');
      if (await previous.exists()) await previous.delete(recursive: true);
    }
    final source = await buildDatabase(root, suffix: marker);
    final folder = Directory('${paths.installed.path}/ar-ibn-kathir/$version');
    await folder.create(recursive: true);
    final db = '${folder.path}/tafsir.db';
    final existingDb = File(db);
    if (await existingDb.exists()) {
      await existingDb.delete();
    }
    await File(source).copy(db);
    String? overridesPath;
    if (overrides != null) {
      overridesPath = '${folder.path}/edits.json';
      await File(overridesPath).writeAsString(jsonEncode(overrides));
    }
    final entry = InstalledTafsir(
      id: 'ar-ibn-kathir',
      version: version,
      sha256: sha ?? 'a' * 64,
      overridesSha256: overridesSha,
      bytes: 4096,
      installedAt: DateTime.now(),
      path: folder.path,
      databasePath: db,
      textEntries: 3,
      overridesPath: overridesPath,
    );
    await TafsirInstalledStore(paths).put(entry);
    return entry;
  }

  test(
    'an installed book reads offline and resolves a shared passage',
    () async {
      await installFixture();
      final engine = LocalTafsirEngine(paths);
      expect(await engine.isInstalled('ar-ibn-kathir'), isTrue);

      final head = await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1));
      expect(head, isNotNull);
      expect(head!.ayah, '1:1');
      expect(head.group, '1:1');
      expect(head.ayahs, ['1:1', '1:2']);
      expect(head.from, '1:1');
      expect(head.to, '1:2');
      expect(head.text, contains('الْحَمْدُ'));

      final shared = await engine.entry(
        'ar-ibn-kathir',
        const TafsirAyah(1, 2),
      );
      expect(shared, isNotNull);
      expect(shared!.group, '1:1');
      expect(shared.text, contains('الْحَمْدُ'));

      expect(
        (await engine.entry('ar-ibn-kathir', const TafsirAyah(2, 255)))!.text,
        contains('الْقَيُّومُ'),
      );
      expect(
        await engine.entry('ar-ibn-kathir', const TafsirAyah(114, 6)),
        isNull,
        reason: 'the last ayah points at a passage with no text',
      );

      expect(
        await engine.entry('en-ibn-kathir', const TafsirAyah(1, 1)),
        isNull,
      );

      final search = await engine.search('ar-ibn-kathir', 'الرحمن');
      expect(search.total, greaterThan(0));
      expect(search.hits.first.excerpt, contains('الرحمن'));

      await engine.close();
    },
  );

  test('owner overrides replace only the passage they name', () async {
    await installFixture(
      overrides: {
        'schema_version': 1,
        'book_id': 'ar-ibn-kathir',
        'base_sha256': 'x',
        'edits': [
          {'ayah_key': '1:1', 'text': '<p>نص معدل</p>'},
        ],
      },
    );
    final engine = LocalTafsirEngine(paths);
    final entry = await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 2));
    expect(entry!.edited, isTrue);
    expect(entry.text, contains('نص معدل'));
    final other = await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 3));
    expect(other!.edited, isFalse);
    expect(other.text, isNot(contains('نص معدل')));
    await engine.close();
  });

  test('a removed book stops being readable and its files go', () async {
    final installed = await installFixture();
    expect(await File(installed.databasePath).exists(), isTrue);
    await TafsirInstalledStore(paths).remove('ar-ibn-kathir');
    expect(await TafsirInstalledStore(paths).list(), isEmpty);
    expect(await File(installed.databasePath).exists(), isFalse);
    final engine = LocalTafsirEngine(paths);
    expect(await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1)), isNull);
    await engine.close();
  });

  test(
    'an unknown or missing verse returns null, never an exception',
    () async {
      await installFixture();
      final engine = LocalTafsirEngine(paths);
      expect(
        await engine.entry('ar-ibn-kathir', const TafsirAyah(3, 200)),
        isNull,
      );
      await engine.close();
    },
  );

  test(
    'a new installed version is visible immediately, not the cache',
    () async {
      await installFixture(marker: 'one', sha: '1' * 64);
      final engine = LocalTafsirEngine(paths);
      final first = await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1));
      expect(first!.text, contains('one'));

      await installFixture(version: '1.1.0', marker: 'two', sha: '2' * 64);
      final second = await engine.entry(
        'ar-ibn-kathir',
        const TafsirAyah(1, 1),
      );
      expect(second!.text, contains('two'));
      expect(second.text, isNot(contains('one')));
      await engine.close();
    },
  );

  test('a rollback to the previous dataset is visible immediately', () async {
    await installFixture(marker: 'one', sha: '1' * 64);
    await installFixture(version: '1.1.0', marker: 'two', sha: '2' * 64);
    final engine = LocalTafsirEngine(paths);
    expect(
      (await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1)))!.text,
      contains('two'),
    );
    // The publisher rolls back: the older version becomes current again.
    await installFixture(marker: 'one', sha: '1' * 64);
    expect(
      (await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1)))!.text,
      contains('one'),
    );
    await engine.close();
  });

  test('deleting the book closes the handle and empties the cache', () async {
    await installFixture(marker: 'one', sha: '1' * 64);
    final engine = LocalTafsirEngine(paths);
    expect(
      await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1)),
      isNotNull,
    );
    // The provider invalidates before the files are removed.
    await engine.invalidate('ar-ibn-kathir');
    await TafsirInstalledStore(paths).remove('ar-ibn-kathir');
    expect(await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1)), isNull);
    // A reinstall is read fresh, not from the old cache.
    await installFixture(marker: 'three', sha: '3' * 64);
    final again = await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1));
    expect(again!.text, contains('three'));
    await engine.close();
  });

  test('invalidate drops every book when no id is given', () async {
    await installFixture(marker: 'one', sha: '1' * 64);
    final engine = LocalTafsirEngine(paths);
    await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1));
    await engine.invalidate();
    await installFixture(marker: 'four', sha: '4' * 64);
    expect(
      (await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1)))!.text,
      contains('four'),
    );
    await engine.close();
  });

  test(
    'an edit-only release is visible without invalidating the engine',
    () async {
      await installFixture(
        sha: '1' * 64,
        overridesSha: 'o' * 64,
        overrides: {
          'schema_version': 1,
          'book_id': 'ar-ibn-kathir',
          'base_sha256': 'x',
          'edits': [
            {'ayah_key': '1:1', 'text': '<p>نسخة أولى</p>'},
          ],
        },
      );
      final engine = LocalTafsirEngine(paths);
      expect(
        (await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1)))!.text,
        contains('أولى'),
      );
      // Same version and database, new overrides file and hash (an edit-only
      // publication). The release identity changes, so the engine reloads.
      final installed = (await TafsirInstalledStore(paths)
          .find('ar-ibn-kathir'))!;
      await File(installed.overridesPath!).writeAsString(
        jsonEncode({
          'schema_version': 1,
          'book_id': 'ar-ibn-kathir',
          'base_sha256': 'x',
          'edits': [
            {'ayah_key': '1:1', 'text': '<p>نسخة ثانية</p>'},
          ],
        }),
      );
      await TafsirInstalledStore(paths).put(
        InstalledTafsir(
          id: installed.id,
          version: installed.version,
          sha256: installed.sha256,
          overridesSha256: 'p' * 64,
          bytes: installed.bytes,
          installedAt: installed.installedAt,
          path: installed.path,
          databasePath: installed.databasePath,
          textEntries: installed.textEntries,
          overridesPath: installed.overridesPath,
        ),
      );
      final second = await engine.entry(
        'ar-ibn-kathir',
        const TafsirAyah(1, 1),
      );
      expect(second!.text, contains('ثانية'));
      expect(second.text, isNot(contains('أولى')));
      await engine.close();
    },
  );

  test('the repository refuses to guess when nothing can serve the book', () {
    final repository = TafsirRepository(local: null, remote: null);
    expect(
      () => repository.entry('ar-ibn-kathir', const TafsirAyah(1, 1)),
      throwsA(isA<TafsirException>()),
    );
  });

  test('the phone reader never fetches tafsir text online', () async {
    final requested = <Uri>[];
    final repository = TafsirRepository(
      local: LocalTafsirEngine(paths),
      remote: RemoteTafsirEngine(
        client: MockClient((request) async {
          requested.add(request.url);
          return http.Response('{}', 200);
        }),
      ),
    );
    await expectLater(
      repository.entry('ar-ibn-kathir', const TafsirAyah(1, 1)),
      throwsA(
        isA<TafsirException>().having(
          (error) => error.problem,
          'problem',
          TafsirProblem.notInstalled,
        ),
      ),
    );
    final page = await repository.search('ar-ibn-kathir', 'الرحمن');
    expect(page.total, 0);
    expect(requested, isEmpty);
  });
}
