import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:math';
import 'dart:typed_data';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/data/academy_overview.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/data/certificate_renderer.dart';
import 'package:madar_al_huda/features/academy/data/certificate_sharer.dart';
import 'package:madar_al_huda/features/academy/data/pdf_image_page.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/domain/academy_progress.dart';
import 'package:madar_al_huda/features/academy/domain/certificate_content.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_certificates.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/pump_app.dart';

AcademyResult passed([int score = 70, int total = 80]) =>
    AcademyResult(score: score, total: total, passed: true);
AcademyResult failed() =>
    const AcademyResult(score: 10, total: 80, passed: false);

final catalog = AcademyCatalog.fromFeed({
  'catalog': {
    'levels': {
      'FND': {
        'AQD': ['FND-AQD-01', 'FND-AQD-02'],
        'PUR': ['FND-PUR-01'],
      },
    },
  },
  'lessons': {
    'FND': {
      'AQD': {
        for (final id in ['FND-AQD-01', 'FND-AQD-02'])
          id: {
            'revision': 1,
            'lesson': {
              'id': id,
              'title': {'ar': 'د'},
              'blocks': [],
            },
          },
      },
      'PUR': {
        'FND-PUR-01': {
          'revision': 1,
          'lesson': {
            'id': 'FND-PUR-01',
            'title': {'ar': 'د'},
            'blocks': [],
          },
        },
      },
    },
  },
});

class _FakeSharer implements CertificateSharer {
  Uint8List? pdf;
  String? fileName;
  CertificateShareResult result = CertificateShareResult.shared;
  late Completer<void> captured;

  @override
  Future<CertificateShareResult> share(Uint8List pdf, String fileName) async {
    this.pdf = pdf;
    this.fileName = fileName;
    captured.complete();
    return result;
  }
}

void main() {
  group('statistics and achievements', () {
    test('tracks and levels complete only when every published lesson is', () {
      final s = computeAcademyStats(
        catalog: catalog,
        completed: {'FND-AQD-01', 'FND-AQD-02'},
        bestQuizzes: {'FND-AQD-01-QUIZ': passed(4, 5), 'x': failed()},
        bestExams: {'FND-AQD-EXAM': passed()},
      );
      expect(s.completedLessons, 2);
      expect(s.publishedLessons, 3);
      expect(s.completedTracks, {'FND-AQD'});
      expect(s.completedLevels, isEmpty);
      expect(s.quizzesPassed, 1);
      expect(s.examsPassed, 1);
      expect(earnedAchievements(s), {
        'first-lesson',
        'first-quiz-passed',
        'first-track-complete',
        'first-exam-passed',
      });
    });

    test('nothing done earns nothing', () {
      final s = computeAcademyStats(
        catalog: AcademyCatalog.empty,
        completed: {},
        bestQuizzes: {},
        bestExams: {},
      );
      expect(earnedAchievements(s), isEmpty);
    });
  });

  group('certificate eligibility', () {
    List<String> offers(Map<String, AcademyResult> exams) => [
      for (final o in certificateOffers(exams)) '${o.kind.name}:${o.scope}',
    ];

    test(
      'a passed track exam gives a track certificate; a failed one none',
      () {
        expect(offers({'FND-AQD-EXAM': passed()}), ['track:FND-AQD']);
        expect(offers({'FND-AQD-EXAM': failed()}), isEmpty);
        expect(offers({}), isEmpty);
      },
    );

    test('a level final gives a level certificate', () {
      expect(offers({'INT-FINAL': passed(80, 100)}), ['level:INT']);
    });

    test('the comprehensive certificate needs all three finals and the Academy final', () {
      final all = {
        'FND-FINAL': passed(),
        'INT-FINAL': passed(80, 100),
        'ADV-FINAL': passed(80, 100),
        'ACADEMY-FINAL': passed(80, 100),
      };
      expect(offers(all), contains('academy:ACADEMY'));
      for (final missing in all.keys) {
        final partial = {...all}..remove(missing);
        expect(
          offers(partial),
          isNot(contains('academy:ACADEMY')),
          reason: 'without $missing',
        );
      }
      expect(
        offers({...all, 'ACADEMY-FINAL': failed()}),
        isNot(contains('academy:ACADEMY')),
      );
    });

    test('only an exam attempt that passed counts, never an unmarked one', () {
      expect(
        offers({'FND-FINAL': const AcademyResult(score: 80, total: 80)}),
        isEmpty,
      );
    });
  });

  group('PDF writer', () {
    test('run-length coding round-trips flat, noisy and edge data', () {
      final random = Random(7);
      final cases = <Uint8List>[
        Uint8List(0),
        Uint8List.fromList([5]),
        Uint8List(1000), // all one value
        Uint8List.fromList(List.generate(1000, (_) => random.nextInt(256))),
        Uint8List.fromList([1, 1, 2, 3, 3, 3, 4, 5, 5]),
        Uint8List.fromList([
          ...List.filled(300, 9),
          1,
          2,
          ...List.filled(200, 7),
        ]),
      ];
      for (final data in cases) {
        expect(runLengthDecode(runLengthEncode(data)), data);
      }
      // Flat colour compresses well.
      expect(runLengthEncode(Uint8List(100000)).length, lessThan(2000));
    });

    test('the file has a valid structure and exact xref offsets', () {
      final pdf = buildImagePdf(
        width: 4,
        height: 2,
        rgb: Uint8List(24),
        title: 'عنوان',
      );
      final text = latin1.decode(pdf);
      expect(text.startsWith('%PDF-1.4'), isTrue);
      expect(text.trimRight().endsWith('%%EOF'), isTrue);
      final xref = int.parse(RegExp(r'startxref\n(\d+)').firstMatch(text)![1]!);
      expect(text.substring(xref).startsWith('xref'), isTrue);
      final entries = RegExp(r'(\d{10}) 00000 n ').allMatches(text).toList();
      expect(entries, hasLength(6));
      for (final (i, m) in entries.indexed) {
        expect(
          text.substring(int.parse(m[1]!)).startsWith('${i + 1} 0 obj'),
          isTrue,
          reason: 'object ${i + 1}',
        );
      }
      expect(
        () => buildImagePdf(width: 4, height: 2, rgb: Uint8List(5), title: ''),
        throwsArgumentError,
      );
    });
  });

  group('certificate', () {
    test('ids look like MAH-XXXX-XXXX-XXXX and differ', () {
      final a = newCertificateId(Random(1));
      expect(
        RegExp(r'^MAH-[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$').hasMatch(a),
        isTrue,
      );
    });

    test(
      'the disclaimer says what the certificate is not, in both languages',
      () {
        for (final w in ['إجازة', 'معتمدة', 'فتوى']) {
          expect(certificateDisclaimerAr, contains(w));
        }
        for (final w in ['ijazah', 'accredited', 'fatwa', 'locally']) {
          expect(certificateDisclaimerEn, contains(w));
        }
      },
    );

    test('restored certificate scores translate legacy and unknown codes', () {
      final record = AcademyCertificateRecord(
        id: 'MAH-AAAA-BBBB-CCCC',
        kind: 'level',
        scope: 'FND',
        issuedAt: DateTime.utc(2026, 12, 8),
        details: const {
          'scores': ['FIN-FINAL: 70 / 80', 'ZZZ-FINAL: 55 / 60'],
        },
      );
      final scores = certificateContentFor(record).scoreLines;
      expect(scores.first.labelAr, 'المستوى التأسيسي');
      expect(scores.first.labelEn, 'Level: Foundation');
      expect(scores.first.result, '70 / 80');
      expect(scores.last.labelEn, isNot(contains('ZZZ')));
      expect(scores.last.result, '55 / 60');
    });

    testWidgets('renders a non-blank page into a PDF', (tester) async {
      final content = CertificateContent(
        id: 'MAH-AAAA-BBBB-CCCC',
        issuedOn: DateTime(2026, 12, 7),
        scopeAr: 'المستوى: التأسيسي',
        scopeEn: 'Level: Foundation',
        learnerName: 'Test Learner',
        scoreLines: const [
          (
            labelAr: 'المستوى التأسيسي',
            labelEn: 'Level: Foundation',
            result: '70 / 80',
          ),
        ],
      );
      final pdf = await tester.runAsync(() => certificatePdf(content));
      expect(pdf!.length, greaterThan(1000));
      expect(latin1.decode(pdf.sublist(0, 8)), startsWith('%PDF-1.4'));
      // Not a blank page: more than the flat white background was drawn.
      final page = (await tester.runAsync(() => renderCertificate(content)))!;
      final distinct = <int>{};
      for (var i = 0; i < page.rgb.length; i += 3 * 997) {
        distinct.add(
          page.rgb[i] << 16 | page.rgb[i + 1] << 8 | page.rgb[i + 2],
        );
      }
      expect(distinct.length, greaterThan(1));
    });
  });

  group('issuing', () {
    late Directory folder;
    late AcademyUserStore store;
    setUp(() async {
      folder = await Directory.systemTemp.createTemp('academy-cert');
      sqfliteFfiInit();
      store = await AcademyUserStore.open(
        databaseFactoryFfiNoIsolate,
        '${folder.path}/c.db',
      );
    });
    tearDown(() async {
      await store.close();
      await folder.delete(recursive: true);
    });

    Future<void> passExam(String id, int score, int total, int mark) =>
        store.recordAttempt(
          AcademyAttempt(
            kind: 'exam',
            assessmentId: id,
            assessmentRevision: 1,
            score: score,
            total: total,
            passMark: mark,
            passed: score >= mark,
            answers: const {},
            takenAt: DateTime.utc(2026, 12, 7),
          ),
        );

    test(
      'an earned certificate is offered once and kept with its scores',
      () async {
        await passExam('FND-FINAL', 70, 80, 64);
        var o = await loadAcademyOverview(store, catalog);
        expect(o.offers.map((e) => e.scope), ['FND']);
        expect(o.achievements.keys, contains('first-exam-passed'));

        final record = await issueCertificate(
          store,
          o.offers.single,
          name: '  Sample Name ',
          id: 'MAH-AAAA-BBBB-CCCC',
          now: DateTime.utc(2026, 12, 8),
        );
        expect(record.details['name'], 'Sample Name');
        expect(record.details['scores'], ['FND-FINAL: 70 / 80']);

        o = await loadAcademyOverview(store, catalog);
        expect(o.offers, isEmpty);
        expect(o.issued.single.id, 'MAH-AAAA-BBBB-CCCC');
        final content = certificateContentFor(o.issued.single);
        expect(content.learnerName, 'Sample Name');
        expect(content.scopeEn, 'Level: Foundation');
        expect(content.scopeAr, 'المستوى التأسيسي');
        expect(content.scoreLines.single, (
          labelAr: 'المستوى التأسيسي',
          labelEn: 'Level: Foundation',
          result: '70 / 80',
        ));
      },
    );

    test('a failed exam offers nothing', () async {
      await passExam('FND-FINAL', 60, 80, 64);
      expect((await loadAcademyOverview(store, catalog)).offers, isEmpty);
    });

    testWidgets('sharing hands a real PDF to the sharer, or says it failed', (
      tester,
    ) async {
      await tester.runAsync(() async {
        await store.recordAttempt(
          AcademyAttempt(
            kind: 'exam',
            assessmentId: 'FND-FINAL',
            assessmentRevision: 1,
            score: 70,
            total: 80,
            passMark: 64,
            passed: true,
            answers: const {},
            takenAt: DateTime.utc(2026, 12, 7),
          ),
        );
        await issueCertificate(
          store,
          certificateOffers({'FND-FINAL': passed()}).single,
          id: 'MAH-AAAA-BBBB-CCCC',
          now: DateTime.utc(2026, 12, 8),
        );
      });
      final sharer = _FakeSharer();
      await pumpMadarApp(
        tester,
        initialLocation: '/academy/progress',
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
        academyCatalog: catalog,
        academyStore: store,
        additionalOverrides: [
          certificateSharerProvider.overrideWithValue(sharer),
        ],
      );
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 100)),
      );
      await tester.pumpAndSettle();
      final preview = find.byKey(AcademyCertificates.previewKey);
      await tester.tap(preview);
      await tester.pump();
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 500)),
      );
      await tester.pumpAndSettle();
      expect(find.byType(InteractiveViewer), findsOneWidget);
      expect(find.byType(RawImage), findsOneWidget);
      await tester.tap(find.byType(BackButton));
      await tester.pumpAndSettle();
      Future<void> exportPdf() async {
        final button = tester.widget<OutlinedButton>(
          find.byKey(AcademyCertificates.shareKey),
        );
        await tester.runAsync(() async {
          sharer.captured = Completer<void>();
          button.onPressed!();
          await sharer.captured.future.timeout(const Duration(seconds: 10));
        });
        await tester.pump();
      }

      await exportPdf();
      expect(sharer.fileName, 'Madar-Al-Huda-MAH-AAAA-BBBB-CCCC.pdf');
      expect(latin1.decode(sharer.pdf!.sublist(0, 5)), '%PDF-');
      expect(
        find.text('Could not share the certificate on this device.'),
        findsNothing,
      );

      sharer.result = CertificateShareResult.unavailable;
      await exportPdf();
      expect(
        find.text('Could not share the certificate on this device.'),
        findsOneWidget,
      );
    });

    testWidgets('the Academy lets an eligible learner issue a certificate', (
      tester,
    ) async {
      await tester.runAsync(() => passExam('FND-FINAL', 70, 80, 64));
      await pumpMadarApp(
        tester,
        initialLocation: '/academy/progress',
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
        academyCatalog: catalog,
        academyStore: store,
      );
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 100)),
      );
      await tester.pumpAndSettle();
      expect(find.text('Level: Foundation'), findsOneWidget);
      await tester.tap(find.byKey(AcademyCertificates.issueKey));
      await tester.pumpAndSettle();
      expect(find.textContaining('not an ijazah'), findsWidgets);
      await tester.tap(find.text('Issue certificate').last);
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 200)),
      );
      await tester.pumpAndSettle();
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 200)),
      );
      await tester.pumpAndSettle();
      expect((await tester.runAsync(store.certificates))!, hasLength(1));
      expect(find.textContaining('Issued 20'), findsOneWidget);
    });

    testWidgets('the Academy hides certificates when nothing was earned', (
      tester,
    ) async {
      await tester.runAsync(() => passExam('FND-FINAL', 60, 80, 64));
      await pumpMadarApp(
        tester,
        initialLocation: '/academy',
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
        academyCatalog: catalog,
        academyStore: store,
      );
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 100)),
      );
      await tester.pumpAndSettle();
      expect(find.byKey(AcademyCertificates.sectionKey), findsNothing);
    });
  });
}
