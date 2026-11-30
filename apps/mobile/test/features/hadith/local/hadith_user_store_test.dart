import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_user_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import 'fixtures.dart';

void main() {
  late Directory folder;
  late DatabaseFactory factory;

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('hadith-user');
    factory = testDatabaseFactory();
  });

  tearDown(() => folder.delete(recursive: true));

  Future<HadithUserStore> open() =>
      HadithUserStore.open(factory, '${folder.path}/user.sqlite');

  test('legacy favorites are imported once and stay in sync', () async {
    final user = await open();
    expect(await user.legacyFavoritesSyncedAt, isNull);
    await user.syncLegacyFavorites({'5913', '5907'});
    await user.syncLegacyFavorites({'5913', '5907'});
    expect((await user.favorites()).map((p) => p.stableId).toSet(), {
      'hadeethenc:5913',
      'hadeethenc:5907',
    });
    expect(await user.legacyFavoritesSyncedAt, isNotNull);

    // An older build removed one; the preference key wins.
    await user.syncLegacyFavorites({'5913'});
    expect((await user.favorites()).map((p) => p.stableId), [
      'hadeethenc:5913',
    ]);
    await user.close();
  });

  test('other favorites are not touched by the legacy sync', () async {
    final user = await open();
    await user.setFavorite('mh:own', value: true);
    await user.syncLegacyFavorites({});
    expect((await user.favorites()).single.stableId, 'mh:own');
    await user.close();
  });

  test('reading, memorization and positions are kept', () async {
    final user = await open();
    await user.setRead('mh:a', HadithReadStatus.read);
    await user.setMemorization(
      'mh:a',
      HadithMemorization.learning,
      reviewAt: DateTime.utc(2026, 12, 7),
    );
    await user.setBookmarked('mh:a', value: true);
    await user.setReadingPosition('book-a', 'mh:a', entryId: 'book-a:1');
    final progress = await user.progress('mh:a');
    expect(progress.read, HadithReadStatus.read);
    expect(progress.memorization, HadithMemorization.learning);
    expect(progress.bookmarked, isTrue);
    expect(progress.reviewAt, DateTime.utc(2026, 12, 7));
    expect(progress.lastReadAt, isNotNull);
    expect(await user.readCount(['mh:a', 'mh:b']), 1);
    expect((await user.readingPosition('book-a'))?.entryId, 'book-a:1');
    await user.close();
  });

  test('the latest reading position is the most recent book read', () async {
    final user = await open();
    expect(await user.latestReadingPosition(), isNull);
    await user.setReadingPosition('book-a', 'mh:a');
    await Future<void>.delayed(const Duration(milliseconds: 5));
    await user.setReadingPosition('book-b', 'mh:z', entryId: '9');
    final latest = await user.latestReadingPosition();
    expect(latest?.bookId, 'book-b');
    expect(latest?.stableId, 'mh:z');
    expect(latest?.entryId, '9');
    expect((await user.readingPosition('book-a'))?.stableId, 'mh:a');
    await user.close();
  });

  test(
    'upgrading from schema 1 keeps every row and adds the review level',
    () async {
      final path = '${folder.path}/user.sqlite';
      // A database exactly as the first release created it.
      final old = await factory.openDatabase(
        path,
        options: OpenDatabaseOptions(
          version: 1,
          onCreate: (db, _) async {
            await hadithUserMigrations.first(db);
            await db.insert('hadith_user_progress', {
              'stable_id': 'hadeethenc:5913',
              'favorite': 1,
              'bookmarked': 1,
              'read_status': 'read',
              'memorization_status': 'learning',
              'review_at': '2026-12-02T00:00:00.000Z',
              'updated_at': '2026-11-30T00:00:00.000Z',
            });
          },
        ),
      );
      await old.close();

      final user = await HadithUserStore.open(factory, path);
      final kept = await user.progress('hadeethenc:5913');
      expect(kept.favorite, isTrue);
      expect(kept.bookmarked, isTrue);
      expect(kept.read, HadithReadStatus.read);
      expect(kept.memorization, HadithMemorization.learning);
      expect(kept.reviewAt, DateTime.utc(2026, 12, 2));
      expect(kept.reviewLevel, 0);
      final db = await factory.openDatabase(path);
      expect(await db.getVersion(), hadithUserSchemaVersion);
      await db.close();
      await user.close();
    },
  );

  test('memorizing schedules reviews, and recalling moves them', () async {
    final user = await open();
    final day = DateTime(2026, 12, 1, 9);
    await user.setMemorization('mh:a', HadithMemorization.planned, now: day);
    expect((await user.progress('mh:a')).reviewAt, isNull);
    await user.setMemorization('mh:a', HadithMemorization.learning, now: day);
    var progress = await user.progress('mh:a');
    expect(progress.reviewAt, DateTime.utc(2026, 12, 2));
    expect(await user.dueForReview(day), isEmpty);
    expect(
      (await user.dueForReview(DateTime(2026, 12, 2, 8))).single.stableId,
      'mh:a',
    );

    await user.recordReview(
      'mh:a',
      remembered: true,
      now: DateTime(2026, 12, 2, 8),
    );
    progress = await user.progress('mh:a');
    expect(progress.reviewLevel, 1);
    expect(progress.reviewAt, DateTime.utc(2026, 12, 5));
    expect(await user.dueForReview(DateTime(2026, 12, 4)), isEmpty);

    await user.recordReview(
      'mh:a',
      remembered: false,
      now: DateTime(2026, 12, 5, 8),
    );
    progress = await user.progress('mh:a');
    expect(progress.reviewLevel, 0);
    expect(progress.reviewAt, DateTime.utc(2026, 12, 6));
    expect(progress.memorization, HadithMemorization.learning);

    // Remembering up the levels ends as memorized, still reviewed later.
    var at = DateTime(2026, 12, 6);
    for (var i = 0; i < 6; i++) {
      await user.recordReview('mh:a', remembered: true, now: at);
      at = (await user.progress('mh:a')).reviewAt!;
    }
    progress = await user.progress('mh:a');
    expect(progress.memorization, HadithMemorization.memorized);
    expect(progress.reviewAt, isNotNull);

    // Clearing forgets the schedule.
    await user.setMemorization('mh:a', HadithMemorization.none, now: at);
    progress = await user.progress('mh:a');
    expect(progress.reviewAt, isNull);
    expect(progress.reviewLevel, 0);
    await user.close();
  });

  test('lists by state and the read list', () async {
    final user = await open();
    await user.setMemorization('mh:p', HadithMemorization.planned);
    await user.setMemorization('mh:l', HadithMemorization.learning);
    await user.setMemorization('mh:m', HadithMemorization.memorized);
    await user.setRead('mh:r1', HadithReadStatus.read);
    await Future<void>.delayed(const Duration(milliseconds: 5));
    await user.setRead('mh:r2', HadithReadStatus.read);
    await user.setRead('mh:u', HadithReadStatus.unread);
    expect(
      (await user.memorizationList({HadithMemorization.planned}))
          .single
          .stableId,
      'mh:p',
    );
    expect(
      (await user.memorizationList({
        HadithMemorization.learning,
        HadithMemorization.memorized,
      })).map((p) => p.stableId).toSet(),
      {'mh:l', 'mh:m'},
    );
    expect(await user.memorizationList({}), isEmpty);
    expect((await user.readList()).map((p) => p.stableId), ['mh:r2', 'mh:r1']);
    await user.close();
  });

  test('a corrupt file is set aside, not deleted', () async {
    await File('${folder.path}/user.sqlite').writeAsString('broken' * 100);
    final user = await HadithUserStore.open(
      factory,
      '${folder.path}/user.sqlite',
      now: DateTime.utc(2026, 11, 30),
    );
    expect(user.recoveredFrom, isNotNull);
    expect(File(user.recoveredFrom!).existsSync(), isTrue);
    expect(await user.favorites(), isEmpty);
    await user.close();
  });

  test('progress survives removing and rebuilding content', () async {
    final local = await openHadithLocal(
      factory: factory,
      root: Directory('${folder.path}/hadith'),
      client: MockClient((_) async => http.Response('', 404)),
      legacyFavorites: '9001',
    );
    await local.content.install(
      HadithPackage.parse(testPackage()),
      sha256: 'x',
      bytes: 1,
    );
    await local.user.setRead('mh:test-1', HadithReadStatus.read);
    await local.packages.remove('test-book');
    await local.content.close();
    await File('${folder.path}/hadith/content.sqlite').delete();
    await local.user.close();

    final again = await openHadithLocal(
      factory: factory,
      root: Directory('${folder.path}/hadith'),
      client: MockClient((_) async => http.Response('', 404)),
      legacyFavorites: '9001',
    );
    expect(
      (await again.user.progress('mh:test-1')).read,
      HadithReadStatus.read,
    );
    expect((await again.user.favorites()).single.stableId, 'hadeethenc:9001');
    await again.close();
  });
}
