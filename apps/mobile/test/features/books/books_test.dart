import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/collection_downloads.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/books/data/book_files.dart';
import 'package:madar_al_huda/features/books/data/book_pages.dart';
import 'package:madar_al_huda/features/books/data/books_store.dart';
import 'package:madar_al_huda/features/books/domain/book.dart';
import 'package:madar_al_huda/features/downloads/data/download_usage.dart';
import 'package:madar_al_huda/features/tafsir/data/tafsir_downloader.dart';
import 'package:madar_al_huda/main.dart' show storageAllowList;
import 'package:material_ui/material_ui.dart';

import '../../core/config/m3_test_fixture.dart' show m3TestPng;
import '../../helpers/pump_app.dart';

const _one = 'bk-000000000001';
const _two = 'bk-000000000002';

/// Made-up bytes: the app checks length and digest, Android reads the PDF.
Uint8List _bytes(int seed, [int length = 50000]) =>
    Uint8List.fromList([for (var i = 0; i < length; i++) (i * seed) % 251]);

Map<String, Object?> _row(
  String id,
  Uint8List file, {
  String ar = 'كتاب تجريبي',
  String en = 'A test book',
  String category = 'fiqh',
  String language = 'ar',
  int pages = 12,
  Map<String, Object?> change = const {},
}) => {
  'id': id,
  'title': {'ar': ar, 'en': en},
  'author': {'ar': 'مؤلف وهمي', 'en': 'Nobody Real'},
  'about': {'ar': 'وصف للتجربة', 'en': 'Made up for a test'},
  'category': category,
  'language': language,
  'pages': pages,
  'bytes': file.length,
  'sha256': '${sha256.convert(file)}',
  'cover': null,
  'rights': {'basis': 'permission', 'holder': 'دار وهمية'},
  'added': '2027-01-10',
  ...change,
};

Map<String, Object?> _feed(List<Map<String, Object?>> rows) => {
  'version': 1,
  'categories': {
    'fiqh': {'ar': 'الفقه', 'en': 'Fiqh'},
    'seerah': {'ar': 'السيرة', 'en': 'Seerah'},
  },
  'books': rows,
};

class _Room implements TafsirSpace {
  _Room([this.free]);
  int? free;

  @override
  Future<int?> freeBytes(String path) async => free;
}

class _Pages implements BookPages {
  _Pages(this.pages, {this.broken = false, this.badPage});

  final int pages;
  final bool broken;
  final int? badPage;
  final drawn = <int>[];
  int closed = 0;

  @override
  Future<OpenBook> open(String path) async {
    if (broken) throw const FormatException('damaged');
    return _Open(this);
  }
}

class _Open implements OpenBook {
  _Open(this.from);
  final _Pages from;

  @override
  int get pages => from.pages;

  @override
  Future<Uint8List> draw(int index, int width) async {
    from.drawn.add(index);
    if (index == from.badPage) throw const FormatException('bad page');
    return m3TestPng();
  }

  @override
  Future<void> close() async => from.closed++;
}

/// Saved files without a disk, for the screens.
class _Shelf implements BookFiles {
  _Shelf({Set<String>? here}) : here = here ?? {};

  final Set<String> here;
  final swept = <BookList>[];
  BookProblem? fails;
  Completer<void>? holds;

  @override
  TafsirSpace get space => _Room();

  @override
  Future<File?> saved(Book book) async =>
      here.contains(book.id) ? File('/${book.fileName}') : null;

  @override
  Future<File> download(
    Book book, {
    void Function(int received)? onProgress,
    bool Function()? stopped,
  }) async {
    onProgress?.call(book.bytes ~/ 2);
    await holds?.future;
    if (stopped?.call() ?? false) throw const DownloadStopped();
    if (fails case final problem?) throw BookException(problem);
    here.add(book.id);
    return File('/${book.fileName}');
  }

  @override
  Future<void> remove(Book book) async => here.remove(book.id);

  @override
  Future<void> sweep(BookList list) async {
    swept.add(list);
    here.removeWhere((id) => list.find(id) == null);
  }
}

void main() {
  final file = _bytes(7);
  final other = _bytes(11, 3000);

  group('the list', () {
    test('a book as the dashboard sends it', () {
      final list = parseBooks(
        _feed([
          _row(_one, file, change: {'cover': 'a' * 16, 'later': 'ignored'}),
        ]),
      );
      final book = list.books.single;
      expect(book.title.inLanguage('en'), 'A test book');
      expect(book.fileUrl.queryParameters, {
        'feed': 'book',
        'id': _one,
        'v': '${sha256.convert(file)}',
      });
      expect(book.coverUrl?.queryParameters['v'], 'a' * 16);
      expect(list.categories['fiqh']?.ar, 'الفقه');
    });

    test('a row that cannot be trusted is left out, the others stay', () {
      final good = _row(_two, other);
      for (final bad in <Map<String, Object?>>[
        {'id': '../../x'},
        {'id': 'bk-1'},
        {'sha256': 'A' * 64},
        {'sha256': null},
        {'bytes': 0},
        {'bytes': maxBookBytes + 1},
        {'bytes': '50000'},
        {'pages': 0},
        {'pages': maxBookPages + 1},
        {'language': 'fr'},
        {
          'title': {'ar': 'x', 'en': ' '},
        },
        {'author': null},
        {'rights': null},
        {
          'rights': {'holder': ''},
        },
      ]) {
        final list = parseBooks(_feed([_row(_one, file, change: bad), good]));
        expect(list.books.map((b) => b.id), [_two], reason: '$bad');
      }
      expect(
        parseBooks(_feed([good, _row(_two, file)])).books.single.bytes,
        other.length,
      );
      expect(
        parseBooks(
          _feed([
            _row(_one, file, change: {'cover': '../x'}),
          ]),
        ).books.single.coverUrl,
        isNull,
      );
    });

    test('a list of another kind is not an empty library', () {
      for (final raw in <Object?>[
        null,
        <Object?>[],
        {'version': 2, 'books': <Object?>[]},
        {'version': 1},
      ]) {
        expect(() => parseBooks(raw), throwsFormatException);
      }
    });
  });

  group('the files', () {
    late Directory root;
    final book = parseBooks(_feed([_row(_one, file)])).books.single;
    late List<http.BaseRequest> asked;

    setUp(() async {
      root = await Directory.systemTemp.createTemp('madar-books');
      asked = [];
    });
    tearDown(() => root.delete(recursive: true));

    BookFiles files(
      FutureOr<http.StreamedResponse> Function(http.BaseRequest) answer, {
      int? free,
    }) => BookFiles(
      () async => root,
      MockClient.streaming((request, _) async {
        asked.add(request);
        return answer(request);
      }),
      space: _Room(free),
    );
    http.StreamedResponse send(List<int> bytes, [int status = 200]) =>
        http.StreamedResponse(
          Stream.fromIterable([
            for (var at = 0; at < bytes.length; at += 10000)
              bytes.sublist(at, (at + 10000).clamp(0, bytes.length)),
          ]),
          status,
        );
    List<String> names() => [
      if (Directory('${root.path}/$booksFolder').existsSync())
        for (final entry in Directory('${root.path}/$booksFolder').listSync())
          entry.uri.pathSegments.last,
    ];
    Matcher fails(BookProblem problem) => throwsA(
      isA<BookException>().having((e) => e.problem, 'problem', problem),
    );

    test('a whole file is kept, and asked for once', () async {
      final shelf = files((_) => send(file));
      final seen = <int>[];
      final saved = await shelf.download(book, onProgress: seen.add);
      expect(await saved.readAsBytes(), file);
      expect(names(), [book.fileName]);
      expect(seen.last, file.length);
      await shelf.download(book);
      expect(asked, hasLength(1));
      expect(asked.single.url, book.fileUrl);
      expect(asked.single.headers.containsKey('Range'), isFalse);
    });

    test('damaged bytes are never kept', () async {
      final wrong = Uint8List.fromList(file)..[30000] ^= 1;
      final shelf = files((_) => send(wrong));
      await expectLater(shelf.download(book), fails(BookProblem.damaged));
      expect(names(), isEmpty);
      expect(await shelf.saved(book), isNull);
      // More bytes than promised end the download at once.
      final long = files((_) => send([...file, 1, 2, 3]));
      await expectLater(long.download(book), fails(BookProblem.damaged));
      expect(names(), isEmpty);
    });

    test('an interrupted download goes on from where it stopped', () async {
      var first = true;
      final shelf = files((request) {
        if (first) {
          first = false;
          return send(file.sublist(0, 20000));
        }
        expect(request.headers['Range'], 'bytes=20000-');
        return send(file.sublist(20000), 206);
      });
      await expectLater(shelf.download(book), fails(BookProblem.network));
      expect(names(), ['${book.fileName}.part']);
      expect(await shelf.saved(book), isNull);
      expect(await (await shelf.download(book)).readAsBytes(), file);
      expect(names(), [book.fileName]);
    });

    test('a server that ignores the part sends the whole file', () async {
      var first = true;
      final shelf = files((_) {
        final part = first;
        first = false;
        return send(part ? file.sublist(0, 20000) : file);
      });
      await expectLater(shelf.download(book), fails(BookProblem.network));
      expect(await (await shelf.download(book)).readAsBytes(), file);
    });

    test('stopping keeps the part and no book', () async {
      final shelf = files((_) => send(file));
      var received = 0;
      await expectLater(
        shelf.download(
          book,
          onProgress: (now) => received = now,
          stopped: () => received >= 20000,
        ),
        throwsA(isA<DownloadStopped>()),
      );
      expect(names(), ['${book.fileName}.part']);
    });

    test('a withdrawn book, a failing server and a full phone', () async {
      await expectLater(
        files((_) => send(const [], 404)).download(book),
        fails(BookProblem.gone),
      );
      await expectLater(
        files((_) => send(const [], 503)).download(book),
        fails(BookProblem.network),
      );
      await expectLater(
        files((_) => throw const SocketException('x')).download(book),
        fails(BookProblem.network),
      );
      asked.clear();
      await expectLater(
        files((_) => send(file), free: file.length).download(book),
        fails(BookProblem.space),
      );
      expect(asked, isEmpty);
    });

    test('files of books that left, or were replaced, are deleted', () async {
      final shelf = files((_) => send(file));
      await shelf.download(book);
      final folder = '${root.path}/$booksFolder';
      final old = '$_one-${'0' * 64}.pdf';
      final gone = '$_two-${'1' * 64}.pdf.part';
      for (final name in [old, gone, 'mine.txt']) {
        await File('$folder/$name').writeAsString('x');
      }
      await shelf.sweep(BookList(books: [book]));
      expect(names(), unorderedEquals([book.fileName, 'mine.txt']));
      await shelf.sweep(const BookList());
      expect(names(), ['mine.txt']);
    });

    test('a list that never came deletes nothing', () async {
      final shelf = files((_) => send(file));
      await shelf.download(book);
      Future<BookList?> load(http.Client client) {
        final container = ProviderContainer(
          overrides: [
            bookFilesProvider.overrideWithValue(shelf),
            hostedFeedProvider.overrideWithValue(
              HostedFeed(client, () async => root),
            ),
          ],
        );
        addTearDown(container.dispose);
        return container.read(booksProvider.future);
      }

      http.Response json(Object? body) => http.Response.bytes(
        utf8.encode(jsonEncode(body)),
        200,
        headers: {'content-type': 'application/json'},
      );
      TestWidgetsFlutterBinding.ensureInitialized();
      expect(
        await load(MockClient((_) async => throw const SocketException('x'))),
        isNull,
      );
      // An older server answers with its page, not with a list.
      expect(
        await load(
          MockClient(
            (_) async => http.Response(
              '<html>',
              200,
              headers: {'content-type': 'text/html'},
            ),
          ),
        ),
        isNull,
      );
      expect(names(), [book.fileName]);
      final list = await load(
        MockClient((_) async => json(_feed([_row(_one, file)]))),
      );
      expect(list?.books.single.id, _one);
      expect(names(), [book.fileName]);
      // Offline again: the last list still opens the book.
      final offline = await load(
        MockClient((_) async => throw const SocketException('x')),
      );
      expect(offline?.books.single.id, _one);
      expect((await load(MockClient((_) async => json(_feed([])))))?.books, []);
      expect(names(), isEmpty);
    });

    test('the storage page counts books, not parts', () async {
      final folder = Directory('${root.path}/$booksFolder')..createSync();
      File('${folder.path}/a.pdf').writeAsBytesSync(List.filled(500, 1));
      File('${folder.path}/b.pdf.part').writeAsBytesSync(List.filled(90, 1));
      final container = ProviderContainer(
        overrides: [downloadRootProvider.overrideWithValue(() async => root)],
      );
      addTearDown(container.dispose);
      expect((await container.read(downloadUsageProvider.future)).library, 500);
    });
  });

  test('places are kept on this phone and survive nonsense', () async {
    expect(storageAllowList, contains(BookPlaces.key));
    final store = InMemoryKeyValueStore();
    ProviderContainer open() {
      final container = ProviderContainer(
        overrides: [keyValueStoreProvider.overrideWithValue(store)],
      );
      addTearDown(container.dispose);
      return container;
    }

    await open().read(bookPlacesProvider.notifier).set(_one, 4);
    expect(open().read(bookPlacesProvider), {_one: 4});
    for (final bad in ['{', '[1]', '{"$_one":-1}', '{"$_one":"4"}']) {
      await store.setString(BookPlaces.key, bad);
      expect(open().read(bookPlacesProvider), isEmpty, reason: bad);
    }
  });

  group('the screens', () {
    late BookList? list;
    late _Shelf shelf;
    late _Pages pages;

    setUp(() {
      list = parseBooks(
        _feed([
          _row(_one, file),
          _row(
            _two,
            other,
            ar: 'السيرة المختصرة',
            en: 'A short life',
            category: 'seerah',
            language: 'en',
            pages: 3,
          ),
        ]),
      );
      shelf = _Shelf();
      pages = _Pages(12);
    });

    Future<KeyValueStore> open(
      WidgetTester tester, {
      String at = AppRoutes.books,
      InMemoryKeyValueStore? store,
      List<Locale> locales = const [Locale('ar')],
      Size size = phoneSize,
    }) => pumpMadarApp(
      tester,
      initialLocation: at,
      store: store,
      deviceLocales: locales,
      size: size,
      additionalOverrides: [
        bookFilesProvider.overrideWithValue(shelf),
        bookPagesProvider.overrideWithValue(pages),
        booksProvider.overrideWith((ref) async {
          if (list case final list?) await shelf.sweep(list);
          return list;
        }),
      ],
    );

    testWidgets('the library shows the section only when a book is out', (
      tester,
    ) async {
      final tile = find.byKey(const ValueKey('library-books'));
      Future<void> look() async {
        await open(tester, at: AppRoutes.library);
        await tester.scrollUntilVisible(
          find.byKey(const ValueKey('library-zakat')),
          200,
          scrollable: find.byType(Scrollable).first,
        );
        await tester.pumpAndSettle();
      }

      await look();
      expect(tile, findsOneWidget);
      list = const BookList();
      await look();
      expect(tile, findsNothing);
      list = null;
      await look();
      expect(tile, findsNothing);
    });

    testWidgets('search and categories', (tester) async {
      await open(tester);
      final one = find.byKey(const ValueKey('book-$_one'));
      final two = find.byKey(const ValueKey('book-$_two'));
      expect(one, findsOneWidget);
      expect(two, findsOneWidget);
      expect(find.textContaining('١٢ صفحة'), findsOneWidget);
      await tester.enterText(find.byKey(const Key('books-search')), 'السيره');
      await tester.pumpAndSettle();
      expect(one, findsNothing);
      expect(two, findsOneWidget);
      await tester.enterText(find.byKey(const Key('books-search')), 'zzz');
      await tester.pumpAndSettle();
      expect(find.text('لا يوجد كتاب مطابق.'), findsOneWidget);
      await tester.enterText(find.byKey(const Key('books-search')), '');
      await tester.tap(find.byKey(const ValueKey('books-category-fiqh')));
      await tester.pumpAndSettle();
      expect(one, findsOneWidget);
      expect(two, findsNothing);
    });

    testWidgets('no list yet and an empty list say different things', (
      tester,
    ) async {
      list = null;
      await open(tester);
      expect(find.textContaining('تعذّر تحميل قائمة الكتب'), findsOneWidget);
      list = const BookList();
      await tester.tap(find.text('حاول مرة أخرى'));
      await tester.pumpAndSettle();
      expect(find.text('لا توجد كتب الآن.'), findsOneWidget);
      await open(tester, at: AppRoutes.book(_one));
      expect(find.text('هذا الكتاب لم يعد متاحًا.'), findsOneWidget);
    });

    testWidgets('download, read, turn from the right, and come back', (
      tester,
    ) async {
      shelf.holds = Completer();
      final store = await open(tester, at: AppRoutes.book(_one));
      expect(find.text('الحقوق: دار وهمية'), findsOneWidget);
      await tester.tap(find.byKey(const Key('book-download')));
      await tester.pump();
      await tester.pump();
      expect(find.text('جارٍ التنزيل: ٥٠٪'), findsOneWidget);
      shelf.holds!.complete();
      await tester.pumpAndSettle();
      expect(find.text('صفحة ١ من ١٢'), findsOneWidget);
      // The next page of an Arabic book comes from the left edge.
      final view = find.byKey(const Key('book-pages'));
      await tester.fling(view, const Offset(300, 0), 1000);
      await tester.pumpAndSettle();
      expect(find.text('صفحة ٢ من ١٢'), findsOneWidget);
      await tester.tap(find.byKey(const Key('book-page-number')));
      await tester.pumpAndSettle();
      await tester.tapAt(
        tester.getCenter(find.byKey(const Key('book-slider'))),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(FilledButton, 'انتقل إلى صفحة'));
      await tester.pumpAndSettle();
      final place =
          (jsonDecode(store.getString(BookPlaces.key)!) as Map)[_one] as int;
      expect(place, inInclusiveRange(4, 7));
      await tester.tap(find.byType(BackButton).last);
      await tester.pumpAndSettle();
      expect(pages.closed, 1);
      expect(find.textContaining('أكمل من صفحة'), findsOneWidget);
      await tester.tap(find.byKey(const Key('book-read')));
      await tester.pumpAndSettle();
      expect(pages.drawn.last, place);
    });

    testWidgets('an English book turns the other way', (tester) async {
      shelf.here.add(_two);
      pages = _Pages(3);
      await open(tester, at: AppRoutes.book(_two));
      await tester.tap(find.byKey(const Key('book-read')));
      await tester.pumpAndSettle();
      await tester.fling(
        find.byKey(const Key('book-pages')),
        const Offset(-300, 0),
        1000,
      );
      await tester.pumpAndSettle();
      expect(find.text('صفحة ٢ من ٣'), findsOneWidget);
    });

    testWidgets('an enlarged page moves and does not turn', (tester) async {
      shelf.here.add(_one);
      await open(tester, at: AppRoutes.book(_one));
      await tester.tap(find.byKey(const Key('book-read')));
      await tester.pumpAndSettle();
      final view = find.byKey(const Key('book-pages'));
      final centre = tester.getCenter(view);
      final a = await tester.startGesture(centre - const Offset(20, 0));
      final b = await tester.startGesture(centre + const Offset(20, 0));
      for (var i = 0; i < 6; i++) {
        await a.moveBy(const Offset(-15, 0));
        await b.moveBy(const Offset(15, 0));
        await tester.pump();
      }
      await a.up();
      await b.up();
      await tester.pumpAndSettle();
      await tester.fling(view, const Offset(300, 0), 1000);
      await tester.pumpAndSettle();
      expect(find.text('صفحة ١ من ١٢'), findsOneWidget);
    });

    testWidgets('a damaged file can be replaced, a bad page retried', (
      tester,
    ) async {
      shelf.here.add(_one);
      pages = _Pages(12, broken: true);
      await open(tester, at: AppRoutes.book(_one));
      await tester.tap(find.byKey(const Key('book-read')));
      await tester.pumpAndSettle();
      expect(find.textContaining('ملف الكتاب تالف'), findsOneWidget);
      await tester.tap(find.text('احذف من الهاتف'));
      await tester.pumpAndSettle();
      expect(shelf.here, isEmpty);
      expect(find.byKey(const Key('book-download')), findsOneWidget);
      await tester.pumpWidget(const SizedBox());
      shelf.here.add(_one);
      pages = _Pages(12, badPage: 0);
      await open(tester, at: AppRoutes.book(_one));
      await tester.tap(find.byKey(const Key('book-read')));
      await tester.pumpAndSettle();
      expect(find.text('تعذّر عرض هذه الصفحة.'), findsOneWidget);
      expect(find.text('صفحة ١ من ١٢'), findsOneWidget);
    });

    testWidgets('a failed download says why and keeps no book', (tester) async {
      for (final (problem, text) in [
        (BookProblem.space, 'لا توجد مساحة كافية على الهاتف.'),
        (BookProblem.damaged, 'وصل الملف تالفًا ولم يُحفظ. حاول مرة أخرى.'),
        (
          BookProblem.network,
          'انقطع التنزيل. حاول مرة أخرى وسيكمل من حيث توقف.',
        ),
      ]) {
        shelf.fails = problem;
        await open(tester, at: AppRoutes.book(_one));
        await tester.tap(find.byKey(const Key('book-download')));
        await tester.pumpAndSettle();
        expect(find.text(text), findsOneWidget);
        expect(find.byKey(const Key('book-download')), findsOneWidget);
      }
    });

    testWidgets('a book withdrawn while it is read closes', (tester) async {
      shelf.here.add(_one);
      final store = await open(tester, at: AppRoutes.book(_one));
      await tester.tap(find.byKey(const Key('book-read')));
      await tester.pumpAndSettle();
      await tester.fling(
        find.byKey(const Key('book-pages')),
        const Offset(300, 0),
        1000,
      );
      await tester.pumpAndSettle();
      list = const BookList();
      ProviderScope.containerOf(
        tester.element(find.byKey(const Key('book-pages'))),
      ).invalidate(booksProvider);
      await tester.pumpAndSettle();
      expect(find.text('هذا الكتاب لم يعد متاحًا.'), findsWidgets);
      expect(find.byKey(const Key('book-pages')), findsNothing);
      expect(shelf.here, isEmpty);
      // The place waits, in case the book comes back.
      expect(store.getString(BookPlaces.key), contains(_one));
    });

    testWidgets('large English text fits, and the shelf lists saved books', (
      tester,
    ) async {
      tester.platformDispatcher.textScaleFactorTestValue = 2;
      addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
      shelf.here.add(_one);
      const english = [Locale('en')];
      await open(tester, locales: english, size: const Size(320, 640));
      expect(tester.takeException(), isNull);
      await open(
        tester,
        at: AppRoutes.book(_one),
        locales: english,
        size: const Size(320, 640),
      );
      expect(find.text('Read'), findsOneWidget);
      expect(tester.takeException(), isNull);
      tester.platformDispatcher.clearTextScaleFactorTestValue();
      await open(tester, at: AppRoutes.downloads);
      await tester.tap(find.byIcon(Icons.library_books_outlined));
      await tester.pumpAndSettle();
      final row = find.byKey(const ValueKey('saved-book-$_one'));
      await tester.scrollUntilVisible(
        row,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(row, findsOneWidget);
      expect(find.byKey(const ValueKey('saved-book-$_two')), findsNothing);
    });
  });
}
