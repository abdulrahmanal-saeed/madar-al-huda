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
