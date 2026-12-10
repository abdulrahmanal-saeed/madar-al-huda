import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/tafsir_journey/data/journey_downloads.dart';
import 'package:madar_al_huda/features/tafsir_journey/data/journey_offline.dart';
import 'package:madar_al_huda/features/tafsir_journey/data/journey_recitation.dart';
import 'package:madar_al_huda/features/tafsir_journey/data/journey_repository.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_content.dart';
import 'package:madar_al_huda/features/tafsir_journey/presentation/journey_unit_panel.dart';
import 'package:material_ui/material_ui.dart';

const scope = (order: 1, verses: ['1:1']);
const article = {
  'type': 'article',
  'id': 'ref-test',
  'scope': '1:1',
  'relation': 'related',
  'previewText': {
    'en': {
      'title': 'Published test resource',
      'body': 'Published text fixture',
    },
  },
};

Map<String, Object?> unitBody({bool published = false}) => {
  'version': 1,
  'visibility': published ? 'published' : 'private_staging',
  'id': 'QTJ-001',
  'title': {'ar': 'وحدة تجريبية', 'en': 'Test unit'},
  'verses': scope.verses,
  'lessons': {
    'ar': {
      'text': 'درس تجريبي',
      'verses': {'1:1': 'شرح تجريبي'},
    },
    'en': {
      'text': 'Lesson text fixture',
      'verses': {'1:1': 'Verse explanation fixture'},
    },
  },
  'activity': 'Optional activity fixture',
  'questionCount': 1,
  'questions': [
    {
      'id': 'Q1',
      'prompt': 'Question fixture',
      'options': [
        {'id': 'A', 'text': 'First option'},
        {'id': 'B', 'text': 'Second option'},
      ],
      'answer': 'B',
      'answerSource': 'Explicit answer B from fixture',
    },
  ],
  'related': [article],
  'editorial': 'approved',
  'rights': 'cleared',
  'revision': List.filled(64, 'f').join(),
  'offlineLicensed': true,
};

class _DownloadStorage extends Fake implements JourneyOffline {
  final Map<int, String> snapshots = {};
  bool failSecond = true;

  @override
  bool get available => true;

  @override
  Future<String?> read(int order) async => snapshots[order];

  @override
  Future<void> save(int order, String json) async {
    if (order == 2 && failSecond) throw Exception('Interrupted write');
    snapshots[order] = json;
  }
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test(
    'release ignores proposed relationships and rejects private visibility',
    () {
      JourneyUnitContent read(
        Map<String, Object?> payload,
        JourneyVisibility expected,
      ) => JourneyUnitContent.decode(
        jsonEncode(payload),
        order: 1,
        verses: scope.verses,
        expected: expected,
      );
      expect(
        () => read(unitBody(), JourneyVisibility.published),
        throwsFormatException,
      );
      final published = read(
        unitBody(published: true),
        JourneyVisibility.published,
      );
      expect(published.related, isEmpty);
      expect(published.canDownload, isTrue);
      final draft = read(unitBody(), JourneyVisibility.privateStaging);
      expect(
        draft.related.single.previewText['en']?.body,
        'Published text fixture',
      );
      expect(draft.canDownload, isFalse);
      expect(draft.media, isEmpty);
      expect(
        () => read({
          ...unitBody(),
          'verses': ['1:2'],
        }, JourneyVisibility.privateStaging),
        throwsFormatException,
      );
    },
  );

  test('clip bounds use the next verse as an exclusive limit and refuse missing times', () async {
    final edition = await MushafEdition.load(rootBundle);
    final ranges = journeyChapterRanges(edition, 0, 50);
    expect(ranges, [
      (surah: 1, first: 1, last: 7, chapterLength: 7),
      (surah: 2, first: 1, last: 43, chapterLength: 286),
    ]);
    expect(journeyClipBounds(ranges.first, (_) => null), (
      start: Duration.zero,
      end: null,
    ));
    expect(
      journeyClipBounds(ranges.last, (verse) => Duration(seconds: verse * 2)),
      (start: const Duration(seconds: 2), end: const Duration(seconds: 88)),
    );
    expect(
      () => journeyClipBounds(ranges.last, (_) => null),
      throwsA(isA<VerseTimingUnavailable>()),
    );
    final inner = journeyChapterRanges(edition, 13, 29).single;
    expect(inner.first, 7);
    expect(inner.last, 22);
    expect(
      () => journeyClipBounds(
        inner,
        (verse) => verse == 23 ? const Duration(seconds: 10) : null,
      ),
      throwsA(isA<VerseTimingUnavailable>()),
    );
  });

  test(
    'download plans show exact size and retry only unfinished units',
    () async {
      final storage = _DownloadStorage();
      final fixture = unitBody(published: true);
      final one = jsonEncode(fixture);
      final two = jsonEncode({...fixture, 'id': 'QTJ-002'});
      final repository = JourneyRepository(
        MockClient((request) async {
          final path = request.url.path;
          if (path.endsWith('QTJ-003.json')) return http.Response('', 404);
          return http.Response(
            path.endsWith('QTJ-001.json') ? one : two,
            200,
            headers: {'content-type': 'application/json'},
          );
        }),
        origin: Uri.https('quran.abdulrahmanalsaeed.com'),
        mode: JourneyVisibility.published,
      );
      final selected = [
        scope,
        (order: 2, verses: scope.verses),
        (order: 3, verses: scope.verses),
      ];
      Future<JourneyDownloadPlan> prepare(JourneyRepository source) =>
          JourneyDownloadPlan.prepare(
            source,
            storage,
            selected,
            language: 'en',
            includeMedia: false,
          );

      final plan = await prepare(repository);
      expect(plan.files, 2);
      expect(plan.unavailable, 1);
      expect(plan.bytes, utf8.encode(one).length + utf8.encode(two).length);
      expect(await plan.save(storage), 1);
      expect(storage.snapshots.keys, [1]);

      storage.failSecond = false;
      final remaining = await prepare(repository);
      expect(remaining.text.keys, [2]);
      expect(await remaining.save(storage), 0);
      expect(storage.snapshots.keys, [1, 2]);

      final private = JourneyRepository(
        MockClient((_) => throw StateError('A draft must not be fetched')),
        origin: Uri.http('127.0.0.1:8786'),
        mode: JourneyVisibility.privateStaging,
      );
      await expectLater(prepare(private), throwsFormatException);
    },
  );

  testWidgets(
    'loads verbatim text, resolves related material and checks the source key inline',
    (tester) async {
      final repository = JourneyRepository(
        MockClient((request) async {
          expect(request.url.path, '/__qtj_preview/units/QTJ-001.json');
          return http.Response(
            jsonEncode(unitBody()),
            200,
            headers: {'content-type': 'application/json'},
          );
        }),
        origin: Uri.parse('http://127.0.0.1:8786'),
        mode: JourneyVisibility.privateStaging,
      );
      final snapshot = await tester.runAsync(() => repository.read(scope));
      expect(snapshot?.content.id, 'QTJ-001');
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            journeyContentProvider(scope).overrideWith(
              (_) async => (
                content: snapshot!.content,
                json: snapshot.json,
                saved: false,
                offline: false,
              ),
            ),
          ],
          child: MaterialApp(
            localizationsDelegates: const [
              ...GlobalMaterialLocalizations.delegates,
            ],
            home: Scaffold(
              body: SingleChildScrollView(
                child: JourneyUnitPanel(
                  query: scope,
                  ayah: '1:1',
                  completed: false,
                  onComplete: () => fail('Draft cannot mark a unit studied'),
                ),
              ),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('Verse explanation fixture'), findsOneWidget);
      expect(find.text('Private editorial preview'), findsOneWidget);
      expect(find.text('Mark unit studied'), findsNothing);
      expect(find.text('Download unit text'), findsNothing);
      await tester.tap(find.text('Related materials'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Published test resource'));
      await tester.pumpAndSettle();
      expect(find.text('Published text fixture'), findsOneWidget);
      await tester.tap(find.text('Related materials'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Knowledge checks'));
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.text('B. Second option'));
      await tester.tap(find.text('B. Second option'));
      await tester.pumpAndSettle();
      expect(find.text('Correct'), findsOneWidget);
      expect(find.text('Explicit answer B from fixture'), findsOneWidget);
    },
  );
}
