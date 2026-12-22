import 'dart:convert';
import 'dart:io';

import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/localization/numbers.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/tafsir/application/tafsir_providers.dart';
import 'package:madar_al_huda/features/tafsir/data/tafsir_repository.dart';
import 'package:madar_al_huda/features/tafsir/domain/tafsir_models.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

/// A published English book and its text, without the network or a database.
final class _FixtureEngine implements TafsirEngine {
  @override
  Future<TafsirEntry?> entry(String bookId, TafsirAyah ayah) async =>
      TafsirEntry(
        bookId: bookId,
        ayah: ayah.key,
        group: ayah.key,
        from: ayah.key,
        to: ayah.key,
        ayahs: [ayah.key],
        text: '<p>Tafsir fixture</p>',
        language: 'en',
        direction: 'ltr',
        version: '1.0.0',
        nameAr: 'Tafsir fixture',
        nameEn: 'Tafsir fixture',
        authorAr: 'Author',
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

TafsirManifest _fixtureManifest() => TafsirManifest(
  schemaVersion: 1,
  datasetVersion: '1.0.0',
  books: [
    TafsirBook(
      id: 'en-ibn-kathir',
      nameAr: 'Tafsir fixture',
      nameEn: 'Tafsir fixture',
      authorAr: 'Author',
      authorEn: 'Author',
      language: 'en',
      direction: 'ltr',
      version: '1.0.0',
      downloadUrl: Uri.parse(
        'https://test.invalid/tafsir-data/en-ibn-kathir/1.0.0/tafsir.db.gz',
      ),
      bytes: 1000,
      sha256: 'a' * 64,
      uncompressedBytes: 4096,
      uncompressedSha256: 'b' * 64,
      coverage: const {'ayahs': 6236},
    ),
  ],
);

List<Override> _tafsirOverrides() => [
  tafsirManifestProvider.overrideWith((ref) async => _fixtureManifest()),
  tafsirEngineProvider.overrideWith((ref) async => _FixtureEngine()),
  tafsirInstalledProvider.overrideWith((ref) async => const []),
];

void main() {
  testWidgets('Arabic page input reaches the last page without network', (
    tester,
  ) async {
    const locale = Locale('ar');
    final l10n = lookupAppLocalizations(locale);
    await pumpMadarApp(
      tester,
      deviceLocales: const [locale],
      initialLocation: AppRoutes.quran,
    );
    await tester.tap(find.byTooltip(l10n.readerIndex));
    await tester.pumpAndSettle();
    final pages = find.widgetWithText(ChoiceChip, l10n.readerPages);
    await tester.ensureVisible(pages);
    await tester.pumpAndSettle();
    await tester.tap(pages);
    await tester.pumpAndSettle();
    final number = find.widgetWithText(TextField, l10n.readerPageInput);
    await tester.enterText(number, '٦٠٥');
    await tester.tap(find.widgetWithText(FilledButton, l10n.readerGo));
    await tester.pumpAndSettle();
    expect(find.text(l10n.readerPageInvalid), findsOneWidget);
    await tester.enterText(number, '٦٠٤');
    await tester.tap(find.widgetWithText(FilledButton, l10n.readerGo));
    await tester.pumpAndSettle();
    final lastPage = decimalFormat('ar').format(604);
    expect(find.textContaining(l10n.readerPageLabel(lastPage)), findsWidgets);
    expect(tester.takeException(), isNull);
  });

  testWidgets('reader search finds a verse with or without a dagger alef', (
    tester,
  ) async {
    const locale = Locale('ar');
    final l10n = lookupAppLocalizations(locale);
    await pumpMadarApp(
      tester,
      deviceLocales: const [locale],
      initialLocation: AppRoutes.quran,
    );
    await tester.tap(find.byTooltip(l10n.readerIndex));
    await tester.pumpAndSettle();

    final field = find.widgetWithText(TextField, l10n.readerSearch);
    for (final query in ['الصواعق', 'الصوعق']) {
      await tester.enterText(field, query);
      await tester.pump(const Duration(milliseconds: 200));
      await tester.pumpAndSettle();
      expect(find.textContaining('وَيُرْسِلُ ٱلصَّوَٰعِقَ'), findsOneWidget);
    }
  });

  testWidgets('the English meaning leaves the verse when the owner stops it', (
    tester,
  ) async {
    final client = MockClient((_) async => http.Response('{}', 404));
    addTearDown(client.close);
    final edition = (await tester.runAsync(
      () => MushafEdition.load(rootBundle),
    ))!;
    Future<void> openVerse(Map<String, Object?>? managed) async {
      await pumpMadarApp(
        tester,
        initialLocation: AppRoutes.tafsir,
        managedLibrary: managed,
        store: InMemoryKeyValueStore({
          LocalReadingPosition.key: jsonEncode([
            MushafEdition.id,
            2,
            255,
            '2026-11-22T00:00:00Z',
          ]),
        }),
        quranApi: QuranApi(
          client,
          'https://test.invalid/quran',
          'public-test-key',
        ),
        additionalOverrides: _tafsirOverrides(),
      );
      await tester.pump(const Duration(milliseconds: 700));
      await tester.pumpAndSettle();
      final text = edition.surahs[1].verses[254];
      final paragraph = tester.renderObject<RenderParagraph>(
        find.byWidgetPredicate(
          (widget) =>
              widget is RichText && widget.text.toPlainText().contains(text),
        ),
      );
      final start = paragraph.text.toPlainText().indexOf(text);
      final box = paragraph
          .getBoxesForSelection(
            TextSelection(baseOffset: start, extentOffset: start + text.length),
          )
          .first;
      await tester.longPressAt(paragraph.localToGlobal(box.toRect().center));
      await tester.pumpAndSettle();
      expect(find.byType(CloseButton), findsOneWidget);
    }

    final feeds = jsonDecode(
      File('test/fixtures/managed/feeds.json').readAsStringSync(),
    ) as Map<String, Object?>;
    Map<String, Object?> library(String moment) =>
        (feeds[moment]! as Map<String, Object?>)['library']!
            as Map<String, Object?>;
    final meaning = find.byTooltip(
      lookupAppLocalizations(const Locale('en')).readerEnglishMeaning,
    );
    await openVerse(library('start'));
    expect(meaning, findsOneWidget);
    await openVerse(library('changed'));
    expect(meaning, findsNothing);
    await openVerse(library('back'));
    expect(meaning, findsOneWidget);
  });

  for (final locale in const [Locale('en'), Locale('ar')]) {
    testWidgets(
      '${locale.languageCode}: long-press opens the selected verse and keeps its position',
      (tester) async {
        final store = InMemoryKeyValueStore({
          LocalReadingPosition.key: jsonEncode([
            MushafEdition.id,
            2,
            255,
            '2026-11-22T00:00:00Z',
          ]),
        });
        final requested = <Uri>[];
        final client = MockClient((request) async {
          requested.add(request.url);
          if (request.url.path.endsWith('/catalog')) {
            return http.Response(
              jsonEncode({
                'chapters': [
                  {'id': 2, 'verses': 286},
                ],
                'tafsirs': [],
                'reciters': [],
              }),
              200,
            );
          }
          return http.Response('{}', 404);
        });
        addTearDown(client.close);
        await pumpMadarApp(
          tester,
          initialLocation: AppRoutes.tafsir,
          deviceLocales: [locale],
          store: store,
          quranApi: QuranApi(
            client,
            'https://test.invalid/quran',
            'public-test-key',
          ),
          additionalOverrides: _tafsirOverrides(),
        );
        // The page is not on the device: after a moment its text is shown.
        await tester.pump(const Duration(milliseconds: 700));
        await tester.pumpAndSettle();
        final l10n = lookupAppLocalizations(locale);
        // Source names live on the licences page only.
        expect(find.text('Quran Foundation'), findsNothing);
        final edition = await tester.runAsync(
          () => MushafEdition.load(rootBundle),
        );
        final text = edition!.surahs[1].verses[254];
        final verse = find.byWidgetPredicate(
          (widget) =>
              widget is RichText && widget.text.toPlainText().contains(text),
        );
        expect(verse.hitTestable(), findsOneWidget);
        final paragraph = tester.renderObject<RenderParagraph>(verse);
        final start = paragraph.text.toPlainText().indexOf(text);
        final boxes = paragraph.getBoxesForSelection(
          TextSelection(baseOffset: start, extentOffset: start + text.length),
        );
        await tester.longPressAt(
          paragraph.localToGlobal(boxes.first.toRect().center),
        );
        await tester.pumpAndSettle();
        expect(
          find.textContaining(
            l10n.readerTafsirFor(
              decimalFormat(locale.languageCode).format(255),
            ),
          ),
          findsOneWidget,
          reason: '$requested',
        );
        // The passage is rendered as selectable runs, not as one Text.
        final passage = find.byWidgetPredicate(
          (widget) =>
              widget is SelectableText &&
              widget.textSpan?.toPlainText().contains('Tafsir fixture') == true,
        );
        expect(passage, findsOneWidget, reason: '$requested');
        expect(
          Directionality.of(tester.element(passage)),
          TextDirection.ltr,
          reason: 'an English passage reads left to right',
        );
        await tester.tap(find.byTooltip(l10n.readerAddBookmark));
        await tester.pumpAndSettle();
        expect(find.byTooltip(l10n.readerRemoveBookmark), findsOneWidget);
        Navigator.of(tester.element(passage)).pop();
        await tester.pumpAndSettle();
        expect(passage, findsNothing);
        expect(verse.hitTestable(), findsOneWidget);
      },
    );
  }
}
