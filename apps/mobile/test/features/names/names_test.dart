import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/names/names_screen.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

Map<String, Object?> feedWith(List<Map<String, Object?>> names) => {
  'library': {'names': names},
};

void main() {
  test('reads the published names and skips incomplete ones', () {
    final names = divineNamesFrom(
      feedWith([
        {
          'id': 'a',
          'number': 1,
          'title': {'ar': 'الرحمن', 'en': 'Ar-Rahman'},
          'body': {'ar': 'شرح تجريبي', 'en': 'Test meaning'},
          'evidence': {'ar': 'دليل تجريبي'},
          'source': 'https://example.com/a',
        },
        {
          'id': 'b',
          'title': {'ar': 'اسم بلا شرح', 'en': ''},
          'body': {'ar': ''},
        },
      ]),
    );
    expect(names.single.name, 'الرحمن');
    expect(names.single.meaning('en'), 'Test meaning');
    expect(names.single.evidence.ar, 'دليل تجريبي');
    expect(names.single.source, Uri.https('example.com', '/a'));
    expect(divineNamesFrom(null), isEmpty);
    final full = divineNamesFrom(
      feedWith([
        {
          'id': 'c',
          'title': {'ar': 'الرحمن', 'en': 'Ar-Rahman'},
          'body': {'ar': 'معنى'},
          'vocalized': 'الرَّحْمَٰنُ',
          'description': {'ar': 'شرح', 'en': 'Explanation'},
          'impact': {'ar': 'أثر'},
          'dua': {'ar': 'دعاء', 'en': 'Supplication'},
        },
      ]),
    ).single;
    expect(full.display, 'الرَّحْمَٰنُ');
    expect(full.description, (ar: 'شرح', en: 'Explanation'));
    expect(full.impact, (ar: 'أثر', en: ''));
    expect(full.dua.en, 'Supplication');
    expect(full.evidence, (ar: '', en: ''));
  });

  testWidgets('lists the names, searches, and opens one', (tester) async {
    await pumpMadarApp(
      tester,
      deviceLocales: const [AppLocales.arabic],
      initialLocation: AppRoutes.names,
      additionalOverrides: [
        divineNamesProvider.overrideWithValue(
          AsyncValue.data(
            divineNamesFrom(
              feedWith([
                for (final (i, name) in ['الرحمن', 'الرحيم', 'الملك'].indexed)
                  {
                    'id': 'n$i',
                    'number': i + 1,
                    'title': {'ar': name, 'en': 'Name $i'},
                    'body': {'ar': 'شرح تجريبي $i'},
                  },
              ]),
            ),
          ),
        ),
      ],
    );
    expect(find.byKey(const ValueKey('name-n0')), findsOneWidget);
    expect(find.byKey(const ValueKey('name-n2')), findsOneWidget);

    await tester.enterText(find.byKey(const Key('names-search')), 'الملك');
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('name-n0')), findsNothing);
    await tester.tap(find.byKey(const ValueKey('name-n2')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('name-detail-title')), findsOneWidget);
    expect(find.text('شرح تجريبي 2'), findsOneWidget);
    expect(find.text('الاسم ٣ من ٣'), findsOneWidget);

    // The last name has no next one; the one before it is a tap away.
    expect(find.byKey(const Key('name-next')), findsNothing);
    await tester.ensureVisible(find.byKey(const Key('name-previous')));
    await tester.tap(find.byKey(const Key('name-previous')));
    await tester.pumpAndSettle();
    expect(find.text('شرح تجريبي 1'), findsOneWidget);
    expect(find.text('الاسم ٢ من ٣'), findsOneWidget);
  });

  testWidgets('finds the verse an evidence cites in the Mushaf', (
    tester,
  ) async {
    TestWidgetsFlutterBinding.ensureInitialized();
    final surahs = (await tester.runAsync(
      () => MushafEdition.load(rootBundle),
    ))!.surahs;
    ({int surah, int ayah, bool only})? cited(String text) =>
        citedVerse(text, surahs);

    expect(cited('الرحمن الرحيم (الفاتحة: 3)'), (
      surah: 1,
      ayah: 3,
      only: true,
    ));
    expect(cited('وكان بالمؤمنين رحيما (الأحزاب: ٤٣).')?.surah, 33);
    expect(cited('العلي العظيم (آل عمران: 26)')?.surah, 3);
    expect(
      cited('دليل المعنى لا الاسم: وتعز من تشاء (آل عمران: 26). مختلف فيه.'),
      (surah: 3, ayah: 26, only: false),
    );
    expect(cited('إن الله هو الحكم (أبو داود: 4955، صححه الألباني)'), isNull);
    expect(cited('الرحمن (الفاتحة: 99)'), isNull);
  });

  testWidgets('says the names are coming when none are published', (
    tester,
  ) async {
    await pumpMadarApp(tester, initialLocation: AppRoutes.names);
    expect(find.byKey(const Key('names-empty')), findsOneWidget);
  });
}
