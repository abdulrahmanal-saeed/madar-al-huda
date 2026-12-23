import 'dart:async';
import 'dart:convert';

import 'package:audio_service/audio_service.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/audio/audio_playback.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/platform/share_picture.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/quran/application/reading_preferences.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/data/verse_timings.dart';
import 'package:madar_al_huda/features/quran/presentation/page_flip_view.dart';
import 'package:madar_al_huda/features/quran/presentation/verse_image.dart';
import 'package:madar_al_huda/features/tafsir/application/tafsir_providers.dart';
import 'package:madar_al_huda/features/tafsir/data/tafsir_repository.dart';
import 'package:madar_al_huda/features/tafsir/domain/tafsir_models.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

const _folder = 'https://cdn.mp3quran.net/audio/maher-muaiqly/r1/';

void main() {
  late MushafEdition edition;
  final l10n = lookupAppLocalizations(const Locale('ar'));
  setUpAll(() async {
    TestWidgetsFlutterBinding.ensureInitialized();
    edition = await MushafEdition.load(rootBundle);
  });

  /// The Mushaf at 2:255 on a small phone. Verse 255 starts at [start] in the
  /// recording, when there are times.
  Future<_Playback> open(
    WidgetTester tester, {
    int? start = 9000,
    ReadingMode mode = ReadingMode.page,
    double textScale = 1,
    PictureSharer? sharer,
  }) async {
    tester.view
      ..physicalSize = const Size(360, 640)
      ..devicePixelRatio = 1;
    tester.platformDispatcher.textScaleFactorTestValue = textScale;
    addTearDown(tester.view.reset);
    addTearDown(tester.platformDispatcher.clearAllTestValues);
    final playback = _Playback();
    final client = MockClient((request) async {
      final path = request.url.path;
      if (path.endsWith('/ayat_timing/reads')) {
        return http.Response(
          jsonEncode([
            if (start != null) {'id': 7, 'folder_url': _folder},
          ]),
          200,
        );
      }
      if (path.endsWith('/ayat_timing')) {
        return http.Response(
          jsonEncode([
            {'ayah': 1, 'start_time': 4000},
            {'ayah': 255, 'start_time': start},
          ]),
          200,
        );
      }
      return http.Response('', 503);
    });
    addTearDown(client.close);
    final quran = QuranApi(client, 'https://test.invalid/quran', 'test');
    await pumpMadarApp(
      tester,
      deviceLocales: const [Locale('ar')],
      initialLocation: AppRoutes.verse(2, 255),
      store: InMemoryKeyValueStore({
        ReadingPreferencesController.key: jsonEncode({
          'fontSize': 22,
          'paper': 'auto',
          'mode': mode.name,
        }),
      }),
      quranApi: quran,
      additionalOverrides: [
        audioPlaybackProvider.overrideWith(() => playback),
        verseTimingApiProvider.overrideWithValue(VerseTimingApi(client, quran)),
        tafsirManifestProvider.overrideWith((ref) async => _manifest),
        tafsirEngineProvider.overrideWith((ref) async => _Engine()),
        tafsirInstalledProvider.overrideWith((ref) async => const []),
        if (sharer != null) pictureSharerProvider.overrideWithValue(sharer),
      ],
    );
    await tester.pump(const Duration(milliseconds: 700));
    await tester.pumpAndSettle();
    return playback;
  }

  Offset verseAt(WidgetTester tester, int ayah) {
    final text = edition.surahs[1].verses[ayah - 1];
    final paragraph = tester.renderObject<RenderParagraph>(
      find
          .byWidgetPredicate(
            (widget) =>
                widget is RichText && widget.text.toPlainText().contains(text),
          )
          .first,
    );
    final start = paragraph.text.toPlainText().indexOf(text);
    final box = paragraph
        .getBoxesForSelection(
          TextSelection(baseOffset: start, extentOffset: start + text.length),
        )
        .first
        .toRect();
    return paragraph.localToGlobal(box.center);
  }

  testWidgets('a tap on a verse offers listening from it, right there', (
    tester,
  ) async {
    final playback = await open(tester);
    await tester.tapAt(verseAt(tester, 255));
    await tester.pumpAndSettle();
    expect(find.text(l10n.readerListenFromVerse), findsOneWidget);
    expect(find.text(l10n.readerTafsir), findsOneWidget);
    await tester.runAsync(() async {
      await tester.tap(find.byKey(const ValueKey('verse-listen')));
      await playback.started.future.timeout(const Duration(seconds: 5));
    });
    await tester.pumpAndSettle();
    expect(playback.queue.first.track.id, startsWith('2:'));
    expect(playback.queue.first.source.start, const Duration(seconds: 9));
    expect(playback.queue[1].source.start, Duration.zero);
    expect(find.byKey(const ValueKey('verse-listen')), findsNothing);
  });

  testWidgets('without times for the verse it says so and offers the surah', (
    tester,
  ) async {
    final playback = await open(tester, start: null);
    await tester.tapAt(verseAt(tester, 255));
    await tester.pumpAndSettle();
    await tester.runAsync(() async {
      await tester.tap(find.byKey(const ValueKey('verse-listen')));
      await Future<void>.delayed(const Duration(milliseconds: 200));
    });
    await tester.pumpAndSettle();
    expect(playback.started.isCompleted, isFalse);
    expect(find.text(l10n.readerVerseAudioUnavailable), findsOneWidget);
    await tester.runAsync(() async {
      await tester.tap(
        find.widgetWithText(SnackBarAction, l10n.readerListenChapter),
      );
      await playback.started.future.timeout(const Duration(seconds: 5));
    });
    expect(playback.queue.first.source.start, isNull);
  });

  for (final scale in [1.0, 2.0]) {
    testWidgets('the tafsir can be read on a small phone, text x$scale', (
      tester,
    ) async {
      await open(tester, textScale: scale);
      await tester.longPressAt(verseAt(tester, 255));
      await tester.pumpAndSettle();
      final passage = find.byWidgetPredicate(
        (widget) =>
            widget is SelectableText &&
            widget.textSpan?.toPlainText().contains('Tafsir 2:255') == true,
      );
      final list = find.ancestor(
        of: find.byKey(const Key('tafsir-book-ar-fixture')),
        matching: find.byType(ListView),
      );
      expect(tester.getSize(list).height, greaterThan(200));
      await tester.dragUntilVisible(passage, list, const Offset(0, -80));
      await tester.pumpAndSettle();
      expect(passage.hitTestable(), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('moving to the next verse changes what is copied', (
    tester,
  ) async {
    final copied = <String>[];
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
      SystemChannels.platform,
      (call) async {
        if (call.method == 'Clipboard.setData') {
          copied.add((call.arguments as Map)['text'] as String);
        }
        return null;
      },
    );
    addTearDown(
      () => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        SystemChannels.platform,
        null,
      ),
    );
    await open(tester);
    await tester.longPressAt(verseAt(tester, 255));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.byTooltip(l10n.tafsirNextVerse));
    await tester.tap(find.byTooltip(l10n.tafsirNextVerse));
    await tester.pumpAndSettle();
    await tester.tap(find.byTooltip(l10n.readerCopy).last);
    await tester.pumpAndSettle();
    expect(copied.single, edition.surahs[1].verses[255]);
    expect(find.text(l10n.readerCopied).hitTestable(), findsOneWidget);
  });

  testWidgets('in the paper mode the page edges still turn the page', (
    tester,
  ) async {
    await open(tester, mode: ReadingMode.flip);
    final before = verseAt(tester, 255);
    await tester.tapAt(Offset(30, before.dy));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('verse-listen')), findsNothing);
    expect(find.byType(PageFlipView), findsOneWidget);
    expect(find.byKey(const ValueKey('flip-page-42')), findsOneWidget);
  });

  testWidgets('verses are shared as a picture, their page or text', (
    tester,
  ) async {
    final pictures = <String>[];
    await open(
      tester,
      sharer: (png, name) async {
        expect(png.sublist(1, 4), 'PNG'.codeUnits);
        pictures.add(name);
        return true;
      },
    );
    Future<void> sheet() async {
      await tester.tapAt(verseAt(tester, 255));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const ValueKey('verse-share')));
      await tester.pumpAndSettle();
    }

    Future<void> send() async {
      await tester.runAsync(() async {
        await tester.tap(find.byKey(const ValueKey('verse-share-send')));
        for (var i = 0; i < 40; i++) {
          await Future<void>.delayed(const Duration(milliseconds: 50));
          await tester.pump();
        }
      });
      await tester.pumpAndSettle();
    }

    await sheet();
    final card = find.byKey(const ValueKey('verse-card'));
    expect(card, findsOneWidget);
    VerseCard shownCard() => tester.widget<VerseCard>(
      find.descendant(
        of: card,
        matching: find.byType(VerseCard),
        matchRoot: true,
      ),
    );
    for (final key in ['verse-look-brand', 'verse-story']) {
      await tester.ensureVisible(find.byKey(ValueKey(key)));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(ValueKey(key)));
      await tester.pumpAndSettle();
    }
    expect(shownCard().look, VerseLook.brand);
    expect(shownCard().story, isTrue);
    await send();
    expect(pictures, ['verse-2-255.png']);
    expect(find.byKey(const ValueKey('verse-share-send')), findsNothing);

    // Back on the page: the verse menu is still open behind the sheet.
    await tester.tap(find.byKey(const ValueKey('verse-share')));
    await tester.pumpAndSettle();
    await tester.tap(find.text(l10n.verseSharePage));
    await tester.pumpAndSettle();
    await send();
    expect(pictures.last, 'mushaf-page-42.png');

    await tester.tap(find.byKey(const ValueKey('verse-share')));
    await tester.pumpAndSettle();
    await tester.tap(find.text(l10n.verseShareText));
    await tester.pumpAndSettle();
    String shown() => tester
        .widget<Text>(find.byKey(const ValueKey('verse-share-text')))
        .data!;
    expect(shown(), contains(edition.surahs[1].verses[254]));
    expect(shown(), contains('/app/quran?surah=2&ayah=255'));
    expect(shown(), isNot(contains('Tafsir')));
    await tester.tap(find.byKey(const ValueKey('verse-share-tafsir')));
    await tester.pumpAndSettle();
    expect(shown(), contains('Tafsir 2:255'));
    expect(shown(), contains('تفسير تجريبي'));
    expect(tester.takeException(), isNull);
  });
}

class _Playback extends AudioPlayback {
  List<QueuedAudio> queue = [];
  final started = Completer<void>.sync();

  @override
  Future<void> startQueue(
    MediaItem track,
    Future<List<QueuedAudio>> Function() resolve,
  ) async {
    queue = await resolve();
    started.complete();
  }
}

final class _Engine implements TafsirEngine {
  @override
  Future<TafsirEntry?> entry(String bookId, TafsirAyah ayah) async =>
      TafsirEntry(
        bookId: bookId,
        ayah: ayah.key,
        group: ayah.key,
        from: ayah.key,
        to: ayah.key,
        ayahs: [ayah.key],
        text: '<p>Tafsir ${ayah.key}</p>',
        language: 'ar',
        direction: 'rtl',
        version: '1.0.0',
        nameAr: 'تفسير تجريبي',
        nameEn: 'Fixture',
        authorAr: 'مؤلف',
        authorEn: 'Author',
        source: 'QUL',
      );

  @override
  Future<TafsirSearchPage> search(
    String bookId,
    String term, {
    int limit = 30,
  }) async => TafsirSearchPage.empty;
}

final _manifest = TafsirManifest(
  schemaVersion: 1,
  datasetVersion: '1.0.0',
  books: [
    TafsirBook(
      id: 'ar-fixture',
      nameAr: 'تفسير تجريبي',
      nameEn: 'Fixture',
      authorAr: 'مؤلف',
      authorEn: 'Author',
      language: 'ar',
      direction: 'rtl',
      version: '1.0.0',
      downloadUrl: Uri.parse('https://test.invalid/tafsir.db.gz'),
      bytes: 1000,
      sha256: 'a' * 64,
      uncompressedBytes: 4096,
      uncompressedSha256: 'b' * 64,
      coverage: const {'ayahs': 6236},
    ),
  ],
);
