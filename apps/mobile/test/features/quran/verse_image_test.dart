import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/deep_links.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/quran/presentation/verse_image.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  late MushafEdition edition;
  setUpAll(() async {
    TestWidgetsFlutterBinding.ensureInitialized();
    edition = await MushafEdition.load(rootBundle);
  });

  Future<Size> pump(
    WidgetTester tester,
    String text, {
    VerseLook look = VerseLook.paper,
    bool story = false,
    double textScale = 1,
  }) async {
    final key = GlobalKey();
    await tester.pumpWidget(
      MaterialApp(
        locale: const Locale('ar'),
        supportedLocales: AppLocales.supported,
        localizationsDelegates: const [
          AppLocalizations.delegate,
          ...GlobalMaterialLocalizations.delegates,
        ],
        home: MediaQuery(
          data: MediaQueryData(textScaler: TextScaler.linear(textScale)),
          child: SingleChildScrollView(
            child: Center(
              child: RepaintBoundary(
                key: key,
                child: VerseCard(
                  heading: 'سُورَةُ البقرة',
                  verses: [(text: text, family: null)],
                  reference: 'البقرة ٢٠١',
                  link: appLinkFor(AppRoutes.verse(2, 201)),
                  look: look,
                  story: story,
                ),
              ),
            ),
          ),
        ),
      ),
    );
    expect(tester.takeException(), isNull);
    final boundary =
        key.currentContext!.findRenderObject()! as RenderRepaintBoundary;
    final image = await tester.runAsync(boundary.toImage);
    expect(image!.width, 360);
    image.dispose();
    return boundary.size;
  }

  testWidgets('the picture holds the whole verse, its place and the app', (
    tester,
  ) async {
    final verse = edition.surahs[1].verses[200];
    await pump(tester, verse);
    expect(find.text(verse, findRichText: true), findsOneWidget);
    expect(find.text('سُورَةُ البقرة'), findsOneWidget);
    expect(find.text('البقرة ٢٠١'), findsOneWidget);
    expect(find.bySemanticsLabel('مدار الهدى'), findsOneWidget);
  });

  testWidgets('a story keeps its size with the longest verse, uncut', (
    tester,
  ) async {
    for (final look in VerseLook.values) {
      for (final ayah in [152, 282]) {
        final verse = edition.surahs[1].verses[ayah - 1];
        expect(
          await pump(tester, verse, look: look, story: true),
          const Size(360, 640),
        );
        final text = tester.renderObject<RenderParagraph>(
          find.text(verse, findRichText: true),
        );
        expect(text.didExceedMaxLines, isFalse);
        expect(text.size.height, lessThanOrEqualTo(480));
      }
    }
  });

  testWidgets('large interface text does not change the picture', (
    tester,
  ) async {
    final verse = edition.surahs[1].verses[200];
    final size = await pump(tester, verse);
    expect(await pump(tester, verse, textScale: 2), size);
  });
}
