import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/app_settings.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/features/academy/data/academy_cache.dart';
import 'package:madar_al_huda/features/academy/data/academy_data.dart';
import 'package:madar_al_huda/features/academy/data/academy_download.dart';
import 'package:madar_al_huda/features/academy/data/academy_reader.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_widgets.dart';
import 'package:material_ui/material_ui.dart';

import 'academy_data_test.dart' show question;

void main() {
  const first = 'FND-AQD-01';
  const second = 'FND-AQD-02';
  late Directory root;
  late AcademyReader reader;
  late List<String> requests;
  late bool offline;
  late int revision;
  late List<String> ids;
  String? fail;
  late ProviderContainer container;

  setUp(() async {
    root = await Directory.systemTemp.createTemp('academy-test');
    requests = [];
    offline = false;
    fail = null;
    ids = [first, second];
    revision = 1;
    final client = MockClient((request) async {
      final query = request.url.queryParameters;
      final id = query['id'];
      requests.add(id ?? query['feed']!);
      if (offline || (fail != null && fail == id)) {
        throw http.ClientException('offline');
      }
      final data = <String, Object?>{'schema': 3, 'protocol': 3};
      if (id == null) {
        expect(query['outline'], '1');
        data.addAll({
          'contentVersion': 'v$revision',
          'planned': {'FND': 80},
          'counts': {'lessons': ids.length},
          'outline': [
            for (final key in ids)
              {
                'id': key,
                'level': 'FND',
                'track': 'AQD',
                'revision': revision,
                'title': {'ar': key},
                'quizId': '$key-QUIZ',
              },
          ],
          'exams': [
            {'id': 'FND-AQD-EXAM', 'questionCount': 10, 'passMark': 6},
          ],
        });
      } else {
        expect(query['feed'], 'academy-lesson');
        data.addAll({
          'id': id,
          'level': 'FND',
          'track': 'AQD',
          'revision': revision,
          'lesson': {'title': id, 'blocks': []},
          'quiz': {
            'id': '$id-QUIZ',
            'questions': [question('$id-Q01')],
          },
          'quizKeys': {
            '$id-Q01': {'revision': 1, 'answer': 'O01'},
            'other': {'revision': 1, 'answer': 'O02'},
          },
        });
      }
      return http.Response(
        jsonEncode(data),
        200,
        headers: {'content-type': 'application/json'},
      );
    });
    reader = AcademyReader(
      HostedFeed(
        client,
        () async => throw UnsupportedError('no device directory'),
      ),
      AcademyCache(() async => root),
      Uri.https('example.org', '/admin/'),
    );
    container = ProviderContainer(
      overrides: [
        appSettingsProvider.overrideWithValue(
          const AppSettings(academyEnabled: true),
        ),
        academyReaderProvider.overrideWithValue(reader),
        academyUserStoreProvider.overrideWith((ref) async => null),
      ],
    );
  });

  tearDown(() async {
    container.dispose();
    if (await root.exists()) await root.delete(recursive: true);
  });

  test(
    'one outline, one requested lesson, no additional request for its quiz',
    () async {
      final index = await reader.outline();
      expect(requests, ['academy-manifest']);
      expect(index.levels['FND']!['AQD'], ids);
      expect(index.lessons[first]!.quiz!.id, '$first-QUIZ');
      expect(index.exams['FND-AQD-EXAM']!.passMark, 6);
      final detail = await reader.lesson(index, first);
      expect(detail.keys.keys, ['$first-Q01']);
      expect(detail.lessons[first]!.quiz!.questions, hasLength(1));
      expect(index.lessons[first]!.body.containsKey('blocks'), isFalse);
      await reader.lesson(index, first);
      await reader.lesson(index, '../not-published');
      expect(requests, ['academy-manifest', first]);
      offline = true;
      final cached = await reader.outline();
      expect((await reader.lesson(cached, first)).keys.keys, ['$first-Q01']);
      await expectLater(
        reader.lesson(cached, second),
        throwsA(isA<http.ClientException>()),
      );
    },
  );

  test(
    'revision change reloads a lesson and withdrawal hides its copy',
    () async {
      await reader.lesson(await reader.outline(), first);
      revision = 2;
      final changed = await reader.lesson(await reader.outline(), first);
      expect(changed.lessons[first]!.revision, 2);
      ids = [second];
      final withdrawn = await reader.lesson(await reader.outline(), first);
      expect(withdrawn.lessons.containsKey(first), isFalse);
      expect(requests.where((id) => id == first), hasLength(2));
    },
  );

  test(
    'online reading survives a storage failure, full save reports it',
    () async {
      await root.delete();
      final index = await reader.outline();
      expect((await reader.lesson(index, first)).keys, isNotEmpty);
      await expectLater(
        reader.outline(download: true),
        throwsA(isA<FileSystemException>()),
      );
    },
  );

  test(
    'interrupted download can resume and save every lesson offline',
    () async {
      final sub = container.listen(academyCatalogProvider, (_, _) {});
      await container.read(academyCatalogProvider.future);
      final task = container.read(academyDownloadProvider.notifier);
      fail = second;
      await task.start();
      expect(container.read(academyDownloadProvider).failed, isTrue);
      fail = null;
      await task.start();
      expect(container.read(academyDownloadProvider).saved, 2);
      expect(requests.where((id) => id == first), hasLength(1));
      offline = true;
      final index = await reader.outline();
      for (final id in ids) {
        expect((await reader.lesson(index, id)).keys, isNotEmpty);
      }
      sub.close();
    },
  );

  testWidgets('manual retry recovers from the first catalog error', (
    tester,
  ) async {
    var attempts = 0;
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          academyCatalogProvider.overrideWith((ref) async {
            if (++attempts == 1) throw const FormatException('offline');
            return reader.parseOutline(
              jsonEncode({
                'schema': 3,
                'protocol': 3,
                'contentVersion': '1',
                'counts': {'lessons': 0},
                'outline': [],
                'planned': {},
                'exams': [],
              }),
            );
          }),
        ],
        child: MaterialApp(
          localizationsDelegates: AppLocalizations.localizationsDelegates,
          supportedLocales: AppLocalizations.supportedLocales,
          home: AcademyPage(
            title: 'test',
            showWhenEmpty: true,
            builder: (_, _, _) => const Text('loaded'),
          ),
        ),
      ),
    );
    await tester.pump();
    await tester.tap(find.byKey(const ValueKey('academy-retry')));
    await tester.pumpAndSettle();
    expect(find.text('loaded'), findsOneWidget);
    expect(attempts, 2);
  });
}
