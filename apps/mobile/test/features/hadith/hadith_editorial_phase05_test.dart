import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_app_data.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';
import 'package:madar_al_huda/features/hadith/presentation/hadith_record_reader.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'fakes.dart';
import 'local/fixtures.dart';

const _id = 'mh:editorial-fixture';
const _reference = {'sourceId': 'test-source', 'citation': 'Synthetic page 12'};
const _editorial = {
  'editorialEnrichment': [
    {
      'id': 'fixture-explanation',
      'type': 'explanation',
      'text': {
        'ar': 'شرح مستقل تجريبي',
        'en': 'Synthetic independent explanation',
      },
      'origin': 'madar_original',
      'references': [_reference],
    },
    {
      'id': 'fixture-parallel',
      'type': 'parallel_narration',
      'text': {
        'ar': 'بيانات الرواية التجريبية',
        'en': 'Synthetic parallel citation',
      },
      'narrators': [
        {'ar': 'اسم موازٍ تجريبي', 'en': 'Synthetic parallel narrator'},
      ],
      'origin': 'madar_original',
      'references': [_reference],
    },
    {
      'id': 'fixture-grading',
      'type': 'grading',
      'text': {'ar': 'حكم تجريبي', 'en': 'Synthetic judgment'},
      'scope': 'parallel_narration',
      'parallelId': 'fixture-parallel',
      'scholar': {'ar': 'باحث تجريبي', 'en': 'Synthetic researcher'},
      'origin': 'madar_original',
      'references': [_reference],
    },
  ],
  'editorialNarrators': [
    {
      'id': 'fixture-companion',
      'role': 'companion',
      'variantId': 'route-a',
      'name': {'ar': 'صحابي تجريبي', 'en': 'Synthetic companion'},
      'sourceReferences': [_reference],
    },
    {
      'id': 'fixture-transmitter',
      'role': 'transmitter',
      'variantId': 'route-b',
      'name': {'ar': 'ناقل تجريبي', 'en': 'Synthetic transmitter'},
      'sourceReferences': [_reference],
    },
  ],
  'editorialGlossary': [
    {
      'id': 'fixture-term',
      'word': 'مُصطلح',
      'meaning': {'ar': 'معنى تجريبي', 'en': 'Synthetic meaning'},
      'sourceId': 'test-source',
      'references': [_reference],
    },
  ],
  'editorialWarnings': [
    {
      'id': 'fixture-warning',
      'type': 'disputed_authenticity',
      'note': {'ar': 'تنبيه تجريبي', 'en': 'Synthetic warning'},
      'references': [_reference],
    },
  ],
};

HadithPackage _package() => HadithPackage.parse(
  testPackage(
    hadiths: [
      testHadith(_id)
        ..['text'] = {'ar': 'کلمة فارسیة للاختبار', 'en': 'Synthetic wording'}
        ..['narrator'] = {'ar': 'راوي المصدر', 'en': 'Imported narrator'}
        ..['editorNote'] = {'ar': 'ملاحظة مستقلة', 'en': 'Independent note'}
        ..addAll(_editorial),
    ],
  ),
);

class _EditorialRepository extends FakeHadithRepository {
  @override
  Future<HadithRecord?> hadith(String stableId) async =>
      _package().recordOf(stableId);
}

void main() {
  test(
    'optional metadata round-trips through the package and local database',
    () async {
      final old = HadithPackage.parse(testPackage()).hadiths.first;
      expect(old.editorial.toJson(), isEmpty);
      final package = _package();
      final record = package.recordOf(_id)!;
      expect(record.narrator.en, 'Imported narrator');
      expect(record.editorial.narrators.map((n) => n.id), [
        'fixture-companion',
        'fixture-transmitter',
      ]);
      expect(record.editorial.narrators.map((n) => n.variantId), [
        'route-a',
        'route-b',
      ]);
      expect(record.editorial.toJson(), _editorial);
      expect(record.sources.map((s) => s.id), contains('test-source'));

      final temp = await Directory.systemTemp.createTemp('hadith-editorial-');
      addTearDown(() => temp.delete(recursive: true));
      final content = await HadithContentStore.open(
        testDatabaseFactory(),
        '${temp.path}/content.sqlite',
      );
      addTearDown(content.close);
      await content.install(package, sha256: 'test', bytes: 1);
      final offline = (await content.hadith(_id))!;
      expect(offline.editorial.toJson(), _editorial);
      expect(offline.editorNote.en, 'Independent note');
      expect(offline.narrator.en, record.narrator.en);
      expect(offline.text.ar, 'کلمة فارسیة للاختبار');
      expect(offline.text.en, 'Synthetic wording');
      for (final query in ['كلمة فارسية', 'independent explanation']) {
        expect(
          (await content.search(HadithQuery(query))).hits.single.stableId,
          _id,
        );
      }
      final grading = offline.editorial.enrichment.last;
      expect(grading.scope, 'parallel_narration');
      expect(grading.parallelId, 'fixture-parallel');
      expect(
        (await content.search(
          const HadithQuery('Synthetic parallel narrator', narratorOnly: true),
        )).hits,
        isEmpty,
      );
      for (final query in ['ناقل تجريبي', 'synthetic transmitter']) {
        final results = await content.search(
          HadithQuery(query, narratorOnly: true),
        );
        expect(results.hits.single.stableId, _id);
      }
      expect(
        (await content.search(const HadithQuery('text', narratorOnly: true)))
            .hits,
        isEmpty,
      );
    },
  );

  test('a malformed or unattributed editorial entry is rejected', () {
    final missingEnglish = testHadith(_id)
      ..['editorialGlossary'] = [
        {
          ..._editorial['editorialGlossary']!.single,
          'meaning': {'ar': 'معنى'},
        },
      ];
    expect(
      () => HadithPackage.parse(testPackage(hadiths: [missingEnglish])),
      throwsA(isA<HadithPackageException>()),
    );
    final unknownSource = testHadith(_id)
      ..['editorialGlossary'] = [
        {
          ..._editorial['editorialGlossary']!.single,
          'sourceId': 'unknown-source',
        },
      ];
    expect(
      () => HadithPackage.parse(testPackage(hadiths: [unknownSource])),
      throwsA(isA<HadithPackageException>()),
    );
  });

  test(
    'a private revision and a dangling parallel grading fail package admission',
    () {
      final unpublished = testHadith(_id)
        ..addAll(_editorial)
        ..['reviewStatus'] = 'approved';
      expect(
        () => HadithPackage.parse(testPackage(hadiths: [unpublished])),
        throwsA(isA<HadithPackageException>()),
      );
      final adapted = testHadith(_id)
        ..['editorialEnrichment'] = [
          {
            ..._editorial['editorialEnrichment']!.first,
            'origin': 'third_party',
            'usage': 'adapted',
            'materialSourceIds': ['test-source'],
          },
        ];
      expect(
        () => HadithPackage.parse(testPackage(hadiths: [adapted])),
        throwsA(isA<HadithPackageException>()),
      );
      final dangling = testHadith(_id)
        ..['editorialEnrichment'] = [_editorial['editorialEnrichment']!.last];
      expect(
        () => HadithPackage.parse(testPackage(hadiths: [dangling])),
        throwsA(isA<HadithPackageException>()),
      );
    },
  );

  for (final arabic in [false, true]) {
    testWidgets(
      'editorial notes, glossary and warnings render in ${arabic ? 'Arabic' : 'English'}',
      (tester) async {
        await pumpMadarApp(
          tester,
          initialLocation: AppRoutes.hadith,
          deviceLocales: [
            arabic ? const Locale('ar', 'EG') : const Locale('en', 'US'),
          ],
          additionalOverrides: [
            hadithRepositoryProvider.overrideWith(
              (_) => _EditorialRepository(),
            ),
            hadithProgressStoreProvider.overrideWith(
              (_) => FakeProgressStore(),
            ),
            hadithPackagesProvider.overrideWith((_) => FakePackages()),
          ],
        );
        final context = tester.element(find.byType(Scaffold).first);
        Navigator.of(context).push(
          MaterialPageRoute<void>(
            builder: (_) => HadithRecordReaderScreen(
              items: const [(stableId: _id, number: null)],
            ),
          ),
        );
        await tester.pumpAndSettle();
        expect(
          find.text(arabic ? 'خلاف في صحة الحديث' : 'Disputed authenticity'),
          findsOneWidget,
        );
        final scrollable = find
            .descendant(
              of: find.byType(HadithRecordView),
              matching: find.byType(Scrollable),
            )
            .first;
        for (final label in [
          arabic ? 'صحابي تجريبي' : 'Synthetic companion',
          arabic ? 'معنى تجريبي' : 'Synthetic meaning',
          arabic ? 'شرح مستقل تجريبي' : 'Synthetic independent explanation',
          arabic ? 'حكم العالم على الرواية الموازية · fixture-parallel' : 'Scholarly grading of the parallel narration · fixture-parallel',
          arabic ? 'ملاحظة مستقلة' : 'Independent note',
        ]) {
          final text = find.text(label);
          await tester.scrollUntilVisible(text, 180, scrollable: scrollable);
          expect(text, findsOneWidget);
        }
      },
    );
  }
}
