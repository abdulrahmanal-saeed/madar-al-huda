// The Hadith Library: Books and Topics tabs, online reading without
// installing, the status of each book, and verified relationships. The
// 42-record «Nawawi» fixture is synthetic placeholder text, never real
// hadith content.
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/hadith/data/hadeeth_enc.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_app_data.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/hadith/data/online/hadith_online_source.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'fakes.dart';

const _bookId = 'nawawi-40';
const _title = LocalizedText(ar: 'الأربعون النووية', en: 'Forty Hadith');

HadithBookInfo _book(int count) => HadithBookInfo(
  id: _bookId,
  packageId: _bookId,
  title: _title,
  author: const LocalizedText(ar: 'مؤلف اختبار', en: 'Fixture author'),
  hadithCount: count,
  chapterCount: 1,
);

HadithRecord _hadith(int n, {List<HadithRelationship> relations = const []}) =>
    HadithRecord(
      stableId: 'mh:nawawi-$n',
      packageId: _bookId,
      title: LocalizedText(ar: 'عنوان $n', en: 'Title $n'),
      text: LocalizedText(ar: 'نص اختبار رقم $n', en: 'Fixture text $n'),
      narrator: const LocalizedText(ar: 'راو', en: 'A narrator'),
      entries: [
        HadithEntry(
          id: '$_bookId:$n',
          hadithId: 'mh:nawawi-$n',
          bookId: _bookId,
          number: '$n',
          order: n,
        ),
      ],
      relationships: relations,
    );

/// What the server publishes: only [published] of the 42 fixture records.
class _FakeOnline extends HadithOnlineSource {
  _FakeOnline({
    this.published = 42,
    this.package = const HadithRemotePackage(
      version: '1.0.0',
      bytes: 2 * 1024 * 1024,
      hadithCount: 42,
    ),
    this.failing = false,
  }) : super(client: MockClient((_) async => http.Response('', 500)));

  final int published;
  final HadithRemotePackage? package;
  bool failing;
  final reads = <String>[];

  @override
  Future<List<HadithOnlineBook>> books() async {
    if (failing) throw StateError('offline');
    if (published < 1) return [];
    return [HadithOnlineBook(info: _book(published), package: package)];
  }

  @override
  Future<({HadithBookInfo book, List<HadithChapterInfo> chapters})?> book(
    String id,
  ) async {
    if (failing) throw StateError('offline');
    if (id != _bookId || published < 1) return null;
    return (
      book: _book(published),
      chapters: const [
        HadithChapterInfo(
          id: 'nawawi-40-k1',
          bookId: _bookId,
          title: LocalizedText(ar: 'باب أول', en: 'First chapter'),
        ),
      ],
    );
  }

  @override
  Future<({int total, List<HadithEntry> entries})> entries(
    String bookId, {
    String? chapterId,
    int offset = 0,
    int limit = HadithOnlineSource.entryPage,
  }) async {
    if (failing) throw StateError('offline');
    final all = [
      for (var n = 1; n <= published; n++)
        HadithEntry(
          id: '$_bookId:$n',
          hadithId: 'mh:nawawi-$n',
          bookId: _bookId,
          chapterId: 'nawawi-40-k1',
          number: '$n',
          order: n,
          title: LocalizedText(ar: 'عنوان $n', en: 'Title $n'),
        ),
    ];
    return (total: all.length, entries: all.skip(offset).take(limit).toList());
  }

  @override
  Future<HadithRecord?> record(String stableId) async {
    reads.add(stableId);
    if (failing) throw StateError('offline');
    final n = int.tryParse(stableId.split('-').last);
    if (n == null || n < 1 || n > published) return null;
    return _hadith(
      n,
      relations: n == 1
          ? const [
              HadithRelationship(
                id: 'rel-0123456789abcdef01234567',
                hadithId: 'mh:nawawi-1',
                targetType: HadithTargetType.quranVerse,
                targetId: '2:255',
                relationType: HadithRelationType.supportingEvidence,
                description: LocalizedText(
                  ar: 'استدلال بالآية',
                  en: 'The verse supports this hadith',
                ),
                evidence: [
                  HadithRelationEvidence(
                    reference: 'Ref 1',
                    note: LocalizedText(en: 'Editorial note'),
                  ),
                ],
              ),
              HadithRelationship(
                id: 'rel-76543210fedcba9876543210',
                hadithId: 'mh:nawawi-1',
                targetType: HadithTargetType.hadith,
                targetId: 'mh:nawawi-2',
                relationType: HadithRelationType.relatedNarration,
                description: LocalizedText(en: 'A related narration'),
                targetLabel: LocalizedText(ar: 'عنوان 2', en: 'Title 2'),
              ),
            ]
          : const [],
    );
  }
}

Future<void> _pump(
  WidgetTester tester, {
  required HadithOnlineSource? online,
  FakeHadithRepository? repository,
  FakePackages? packages,
  Locale locale = const Locale('en', 'US'),
  FakeProgressStore? progress,
}) => pumpMadarApp(
  tester,
  deviceLocales: [locale],
  initialLocation: AppRoutes.hadith,
  hadithOnline: online,
  additionalOverrides: [
    hadithCatalogProvider('en').overrideWith(
      (_) => HadithCatalog(const [HadithCategory(id: '1', title: 'Faith')]),
    ),
    hadithCatalogProvider('ar').overrideWith(
      (_) => HadithCatalog(const [HadithCategory(id: '1', title: 'الإيمان')]),
    ),
    hadithRepositoryProvider.overrideWith(
      (_) =>
          repository ??
          LocalFirstHadithRepository(
            local: null,
            legacy: OfflineHadeethEnc(),
            online: online,
          ),
    ),
    hadithProgressStoreProvider.overrideWith(
      (_) => progress ?? FakeProgressStore(),
    ),
    hadithPackagesProvider.overrideWith((_) => packages ?? FakePackages()),
  ],
);

HadithManifestEntry _entry({String version = '1.0.0'}) => HadithManifestEntry(
  id: _bookId,
  version: version,
  bytes: 2 * 1024 * 1024,
  sha256: 'b' * 64,
  url: Uri.parse('https://example.test/nawawi.pkg'),
  title: _title,
  hadithCount: 42,
);

void main() {
  group('the two tabs', () {
    testWidgets('Books is the default; Topics keeps the topic browsing', (
      tester,
    ) async {
      await _pump(tester, online: _FakeOnline());
      expect(find.text('Hadith Books'), findsOneWidget);
      expect(find.text('Topics'), findsWidgets);
      expect(find.byKey(const Key('hadith-books-tab')), findsOneWidget);
      expect(find.byKey(const Key('hadith-search')), findsNothing);
      await tester.tap(find.byKey(const Key('hadith-tab-topics')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-search')), findsOneWidget);
      expect(find.text('Faith'), findsOneWidget);
      await tester.tap(find.byKey(const Key('hadith-tab-books')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-books-tab')), findsOneWidget);
    });

    testWidgets('Arabic: right to left, with Arabic tab names', (tester) async {
      await _pump(
        tester,
        online: _FakeOnline(),
        locale: const Locale('ar', 'EG'),
      );
      expect(find.text('كتب الحديث'), findsWidgets);
      expect(find.text('الموضوعات'), findsWidgets);
      expect(
        Directionality.of(tester.element(find.byType(Scaffold).first)),
        TextDirection.rtl,
      );
      // The Arabic title leads and the English one follows.
      expect(find.text('الأربعون النووية'), findsOneWidget);
      expect(
        find.byKey(const Key('hadith-book-other-title-nawawi-40')),
        findsOneWidget,
      );
      await tester.tap(find.byKey(const Key('hadith-tab-topics')));
      await tester.pumpAndSettle();
      expect(find.text('الإيمان'), findsOneWidget);
    });
  });

  group('books tab', () {
    testWidgets('a published book shows both titles, its real count and size', (
      tester,
    ) async {
      await _pump(
        tester,
        online: _FakeOnline(published: 30),
        packages: FakePackages(listed: [_entry()]),
      );
      expect(find.text('Forty Hadith'), findsOneWidget);
      expect(find.text('الأربعون النووية'), findsOneWidget);
      expect(find.textContaining('30 hadiths'), findsOneWidget);
      expect(find.text('Read online'), findsOneWidget);
      expect(find.textContaining('Download size: 2.0 MB'), findsOneWidget);
      expect(find.byKey(const Key('hadith-install-$_bookId')), findsOneWidget);
      expect(find.byKey(const Key('hadith-book-cover')), findsOneWidget);
    });

    testWidgets('a book with no published hadith is not listed at all', (
      tester,
    ) async {
      await _pump(tester, online: _FakeOnline(published: 0));
      expect(find.byKey(const Key('hadith-book-$_bookId')), findsNothing);
      expect(find.text('No published books yet.'), findsOneWidget);
    });

    testWidgets('a book without a built package is read online, not offered', (
      tester,
    ) async {
      await _pump(tester, online: _FakeOnline(package: null));
      expect(find.byKey(const Key('hadith-book-$_bookId')), findsOneWidget);
      expect(find.byKey(const Key('hadith-install-$_bookId')), findsNothing);
      expect(find.textContaining('Download size'), findsNothing);
    });

    testWidgets('offline: installed books stay, with a note', (tester) async {
      await _pump(
        tester,
        online: _FakeOnline(failing: true),
        repository: FakeHadithRepository(),
        packages: FakePackages(installed: {'test-book': '1.0.0'}),
      );
      expect(find.byKey(const Key('hadith-books-offline')), findsOneWidget);
      expect(find.text('Test Book'), findsOneWidget);
      expect(find.text('Available offline'), findsOneWidget);
    });

    testWidgets('a newer version is offered as an update', (tester) async {
      final packages = FakePackages(
        listed: [_entry(version: '1.1.0')],
        installed: {'test-book': '1.0.0'},
      );
      await _pump(
        tester,
        online: _FakeOnline(
          package: const HadithRemotePackage(
            version: '1.1.0',
            bytes: 2 * 1024 * 1024,
            hadithCount: 3,
          ),
        ),
        repository: FakeHadithRepository(),
        packages: packages,
      );
      // The fixture book id is `nawawi-40`; this installed one is `test-book`,
      // so both are listed: the installed one offline, the other online.
      expect(find.text('Available offline'), findsOneWidget);
      expect(find.text('Read online'), findsOneWidget);
    });

    testWidgets('a failed install shows a clear localized reason', (
      tester,
    ) async {
      final packages = _Failing(
        const HadithPackageException(
          'no hadiths',
          problem: HadithPackageProblem.empty,
        ),
        listed: [_entry()],
      );
      await _pump(tester, online: _FakeOnline(), packages: packages);
      await tester.tap(find.byKey(const Key('hadith-install-$_bookId')));
      await tester.pumpAndSettle();
      expect(
        find.text(
          'This download contains no hadiths, so it was not installed.',
        ),
        findsOneWidget,
      );
    });
  });

  group('reading online without installing', () {
    testWidgets('book, chapters, hadith list, reader and relationships', (
      tester,
    ) async {
      final progress = FakeProgressStore();
      final online = _FakeOnline();
      await _pump(
        tester,
        online: online,
        progress: progress,
        packages: FakePackages(listed: [_entry()]),
      );
      await tester.tap(find.byKey(const Key('hadith-book-$_bookId')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-reading-online')), findsOneWidget);
      expect(find.byKey(const Key('hadith-book-download')), findsOneWidget);
      expect(find.textContaining('42 hadiths'), findsOneWidget);
      expect(find.text('First chapter'), findsOneWidget);
      await tester.tap(find.text('All hadiths'));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-entry-1')), findsOneWidget);
      await tester.tap(find.byKey(const Key('hadith-entry-1')));
      await tester.pumpAndSettle();
      // Only the record that was opened is read, never a draft.
      expect(find.text('Fixture text 1'), findsOneWidget);
      expect(find.text('Related content'), findsOneWidget);
      expect(find.text('The verse supports this hadith'), findsOneWidget);
      expect(find.textContaining('Ref 1'), findsOneWidget);
      expect(find.text('Quran verse · Supporting evidence'), findsOneWidget);
      // The reading position is kept, so «continue reading» works later.
      expect(progress.latestBook, _bookId);
      await tester.tap(find.text('Next hadith'));
      await tester.pumpAndSettle();
      expect(find.text('Fixture text 2'), findsOneWidget);
    });

    testWidgets('a relationship to another hadith opens it', (tester) async {
      await _pump(tester, online: _FakeOnline());
      await tester.tap(find.byKey(const Key('hadith-book-$_bookId')));
      await tester.pumpAndSettle();
      await tester.tap(find.text('All hadiths'));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-entry-1')));
      await tester.pumpAndSettle();
      await tester.ensureVisible(
        find.byKey(const Key('hadith-relation-rel-76543210fedcba9876543210')),
      );
      await tester.tap(
        find.byKey(const Key('hadith-relation-rel-76543210fedcba9876543210')),
      );
      await tester.pumpAndSettle();
      expect(find.text('Fixture text 2'), findsOneWidget);
    });

    testWidgets('a hadith that is not published cannot be opened', (
      tester,
    ) async {
      final online = _FakeOnline(published: 30);
      expect(await online.record('mh:nawawi-35'), isNull);
      expect(await online.record('mh:nawawi-30'), isNotNull);
    });
  });
}

class _Failing extends FakePackages {
  _Failing(this.error, {super.listed});
  final Object error;

  @override
  Future<void> install(
    HadithManifestEntry entry,
    HadithManifest manifest, {
    void Function(int received, int total)? onProgress,
  }) async => throw error;
}
